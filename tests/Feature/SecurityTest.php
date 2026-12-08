<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Totp;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Two-factor sign-in, single sign-on (OpenID Connect) and language.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;
    protected User $user;

    const ISSUER = 'https://idp.example.com';

    /** Nonce sent in the last authorization request (echoed back by the IdP) */
    protected ?string $nonce = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['max_users' => 10]);
        $this->admin  = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'email' => 'admin@acme.com']);
        $this->user   = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'manager', 'email' => 'ana@acme.com']);
    }

    // -----------------------------------------------------------------------
    // TOTP
    // -----------------------------------------------------------------------

    public function test_totp_matches_the_rfc_6238_test_vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        // RFC 6238 appendix B (SHA-1), last 6 digits
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertSame('081804', Totp::code($secret, 1111111109));
        $this->assertSame('050471', Totp::code($secret, 1111111111));
        $this->assertSame('005924', Totp::code($secret, 1234567890));

        $this->assertNotNull(Totp::verify($secret, '287082', 59 + 30));   // one step of drift
        $this->assertNull(Totp::verify($secret, '287082', 59 + 90));      // too old
        $this->assertNull(Totp::verify($secret, 'abcdef', 59));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }

    // -----------------------------------------------------------------------
    // Two-factor
    // -----------------------------------------------------------------------

    protected function enableTwoFactor(User $user): array
    {
        $this->actingAs($user)->post(route('two-factor.enable'), ['password' => 'password'])->assertSessionHas('success');
        $secret = $user->fresh()->two_factor_secret;

        $this->actingAs($user)->get(route('profile.edit'))
             ->assertInertia(fn (Assert $page) => $page
                 ->where('twoFactor.pending', true)
                 ->where('twoFactor.secret', $secret)
                 ->where('twoFactor.uri', fn ($uri) => str_starts_with($uri, 'otpauth://totp/')));

        $this->actingAs($user)->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $response = $this->actingAs($user)->post(route('two-factor.confirm'), ['code' => Totp::code($secret)]);
        $response->assertSessionHas('recoveryCodes');

        return [$secret, session('recoveryCodes')];
    }

    public function test_two_factor_setup_and_sign_in_with_code_and_recovery_code(): void
    {
        $this->actingAs($this->user)->post(route('two-factor.enable'), ['password' => 'wrong'])->assertSessionHasErrors('password');

        [$secret, $codes] = $this->enableTwoFactor($this->user);
        $this->assertTrue($this->user->fresh()->hasTwoFactor());
        $this->assertCount(8, $codes);
        $this->assertNotSame($secret, $this->user->fresh()->getRawOriginal('two_factor_secret')); // encrypted at rest
        $this->assertTrue(AuditLog::allTenants()->where('action', 'two_factor_enabled')->exists());

        auth()->logout();

        // Password alone is not enough
        $this->post('/login', ['email' => 'ana@acme.com', 'password' => 'password'])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $this->post(route('two-factor.login'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->travel(31)->seconds(); // a fresh time step
        $code = Totp::code($secret);
        $this->post(route('two-factor.login'), ['code' => $code])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->user);

        // The same code cannot be replayed
        auth()->logout();
        $this->post('/login', ['email' => 'ana@acme.com', 'password' => 'password']);
        $this->post(route('two-factor.login'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();

        // A recovery code works once
        $this->post(route('two-factor.login'), ['recovery_code' => strtoupper($codes[0])])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->user);
        $this->assertCount(7, $this->user->fresh()->two_factor_recovery_codes);

        auth()->logout();
        $this->post('/login', ['email' => 'ana@acme.com', 'password' => 'password']);
        $this->post(route('two-factor.login'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_two_factor_challenge_is_throttled_and_expires(): void
    {
        [$secret] = $this->enableTwoFactor($this->user);
        auth()->logout();

        $this->get(route('two-factor.login'))->assertRedirect(route('login')); // nothing pending

        $this->post('/login', ['email' => 'ana@acme.com', 'password' => 'password']);
        foreach (range(1, 5) as $i) {
            $this->post(route('two-factor.login'), ['code' => '000000']);
        }
        $this->post(route('two-factor.login'), ['code' => Totp::code($secret)])
             ->assertSessionHasErrors(['code' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => 60])]);
        $this->assertGuest();

        $this->travel(11)->minutes();
        $this->post(route('two-factor.login'), ['code' => Totp::code($secret)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_organization_can_require_two_factor(): void
    {
        $this->actingAs($this->admin)->put(route('admin.organization.security'), [
            'require_two_factor' => true, 'sso' => ['enabled' => false],
        ])->assertSessionHas('success');

        $this->actingAs($this->user)->get(route('dashboard'))->assertRedirect(route('profile.edit'));
        $this->actingAs($this->user)->get(route('profile.edit'))->assertOk();

        [$secret] = $this->enableTwoFactor($this->user);
        $this->actingAs($this->user)->get(route('dashboard'))->assertOk();

        // Cannot be turned off while required
        $this->actingAs($this->user)->delete(route('two-factor.disable'), ['password' => 'password'])->assertSessionHas('error');
        $this->assertTrue($this->user->fresh()->hasTwoFactor());
    }

    // -----------------------------------------------------------------------
    // Single sign-on
    // -----------------------------------------------------------------------

    protected function configureSso(array $overrides = []): void
    {
        $this->tenant->update(['settings' => ['sso' => array_merge([
            'enabled'         => true,
            'issuer'          => self::ISSUER,
            'client_id'       => 'aec-client',
            'client_secret'   => Crypt::encryptString('s3cret'),
            'allowed_domains' => ['acme.com'],
            'auto_provision'  => false,
            'enforce'         => false,
        ], $overrides)]]);
    }

    /** Fake identity provider signing ID tokens with a fresh RSA key */
    protected function fakeIdentityProvider(array $claims): void
    {
        $key     = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($key);
        openssl_pkey_export($key, $privatePem);
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        // A fresh provider each call: drop earlier stubs and cached keys
        Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            self::ISSUER . '/.well-known/openid-configuration' => Http::response([
                'issuer'                 => self::ISSUER,
                'authorization_endpoint' => self::ISSUER . '/authorize',
                'token_endpoint'         => self::ISSUER . '/token',
                'jwks_uri'               => self::ISSUER . '/jwks',
            ]),
            self::ISSUER . '/jwks' => Http::response(['keys' => [[
                'kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256',
                'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
            ]]]),
            self::ISSUER . '/token' => function ($request) use ($claims, $privatePem) {
                $nonce = $this->nonce;
                $token = JWT::encode(array_merge([
                    'iss' => self::ISSUER, 'aud' => 'aec-client', 'sub' => 'idp-123',
                    'email' => 'ana@acme.com', 'email_verified' => true, 'name' => 'Ana',
                    'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 300,
                ], $claims), $privatePem, 'RS256', 'k1');

                return Http::response(['id_token' => $token, 'access_token' => 'x', 'token_type' => 'Bearer']);
            },
        ]);
    }

    protected function startSso(string $email = 'ana@acme.com'): string
    {
        $response = $this->post(route('sso.start'), ['email' => $email], ['X-Inertia' => 'true']);
        $response->assertStatus(409); // Inertia external redirect
        $location = $response->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith(self::ISSUER . '/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->nonce = $query['nonce'];

        return $query['state'];
    }

    public function test_sso_signs_in_an_existing_user_and_links_the_identity(): void
    {
        $this->configureSso();
        $this->fakeIdentityProvider([]);

        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame('idp-123', $this->user->fresh()->external_id);
        Http::assertSent(fn ($r) => $r->url() === self::ISSUER . '/token' && $r['client_secret'] === 's3cret' && filled($r['code_verifier']));
    }

    public function test_sso_rejects_forged_or_mismatched_responses(): void
    {
        $this->configureSso();

        // Wrong state
        $this->fakeIdentityProvider([]);
        $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => 'forged']))->assertRedirect(route('login'));
        $this->assertGuest();

        // Token for another client
        $this->fakeIdentityProvider(['aud' => 'someone-else']);
        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))
             ->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        // Identity already linked to a different subject
        $this->user->forceFill(['external_id' => 'other-subject'])->save();
        $this->fakeIdentityProvider([]);
        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertSessionHasErrors('email');
        $this->assertGuest();

        // Unknown organization
        $this->post(route('sso.start'), ['email' => 'x@unknown.org'])->assertSessionHasErrors('email');
    }

    public function test_sso_auto_provisions_new_people_from_allowed_domains(): void
    {
        $this->configureSso(['auto_provision' => true]);
        $this->fakeIdentityProvider(['sub' => 'idp-new', 'email' => 'nuevo@acme.com', 'name' => 'Nuevo Empleado']);

        $state = $this->startSso('nuevo@acme.com');
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertRedirect(route('dashboard'));

        $new = User::withoutGlobalScopes()->where('email', 'nuevo@acme.com')->firstOrFail();
        $this->assertAuthenticatedAs($new);
        $this->assertSame('requester', $new->role);
        $this->assertSame($this->tenant->id, $new->tenant_id);
        $this->assertTrue(AuditLog::allTenants()->where('action', 'sso_provisioned')->exists());
    }

    public function test_sso_users_are_exempt_from_local_two_factor_and_password_sign_in_can_be_disabled(): void
    {
        $this->configureSso(['enforce' => true]);
        $this->tenant->update(['settings' => array_merge($this->tenant->fresh()->settings, ['require_two_factor' => true])]);

        $this->post('/login', ['email' => 'ana@acme.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Administrators keep password sign-in as a fallback
        $this->post('/login', ['email' => 'admin@acme.com', 'password' => 'password']);
        $this->assertAuthenticatedAs($this->admin);
        auth()->logout();

        $this->fakeIdentityProvider([]);
        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]));
        $this->assertAuthenticatedAs($this->user);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_admin_configures_sso_and_the_secret_is_never_exposed(): void
    {
        $this->fakeIdentityProvider([]);

        $this->actingAs($this->user)->put(route('admin.organization.security'), [])->assertForbidden();

        $this->actingAs($this->admin)->put(route('admin.organization.security'), [
            'require_two_factor' => false,
            'sso' => ['enabled' => true, 'issuer' => 'http://insecure.example.com', 'client_id' => 'x'],
        ])->assertSessionHasErrors('sso.issuer');

        $this->actingAs($this->admin)->put(route('admin.organization.security'), [
            'require_two_factor' => false,
            'sso' => [
                'enabled' => true, 'issuer' => self::ISSUER, 'client_id' => 'aec-client',
                'client_secret' => 's3cret', 'allowed_domains' => '@Acme.com, acme.es', 'auto_provision' => true,
            ],
        ])->assertSessionHas('success');

        $sso = $this->tenant->fresh()->settings['sso'];
        $this->assertSame(['acme.com', 'acme.es'], $sso['allowed_domains']);
        $this->assertSame('s3cret', Crypt::decryptString($sso['client_secret']));

        // Blank secret keeps the stored one
        $this->actingAs($this->admin)->put(route('admin.organization.security'), [
            'sso' => ['enabled' => true, 'issuer' => self::ISSUER, 'client_id' => 'aec-client', 'client_secret' => '', 'allowed_domains' => 'acme.com'],
        ])->assertSessionHas('success');
        $this->assertSame('s3cret', Crypt::decryptString($this->tenant->fresh()->settings['sso']['client_secret']));

        $this->actingAs($this->admin)->get(route('admin.organization.edit'))
             ->assertInertia(fn (Assert $page) => $page
                 ->where('security.sso.has_secret', true)
                 ->missing('security.sso.client_secret'));

        $log = AuditLog::allTenants()->where('action', 'security_settings_updated')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('client_secret', json_encode($log->new_value));
    }

    public function test_an_organization_cannot_claim_public_or_foreign_sso_domains(): void
    {
        $this->fakeIdentityProvider([]);
        $payload = fn (string $domains) => ['sso' => [
            'enabled' => true, 'issuer' => self::ISSUER, 'client_id' => 'aec-client',
            'client_secret' => 's3cret', 'allowed_domains' => $domains, 'auto_provision' => true,
        ]];

        // Public mailbox providers
        $this->actingAs($this->admin)->put(route('admin.organization.security'), $payload('gmail.com'))
             ->assertSessionHasErrors('sso.allowed_domains');

        // A domain whose people already belong to another organization
        $other = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $other->id, 'email' => 'boss@victim.com']);
        $this->actingAs($this->admin)->put(route('admin.organization.security'), $payload('victim.com'))
             ->assertSessionHasErrors('sso.allowed_domains');

        // A domain another organization already lists
        $other->update(['settings' => ['sso' => ['allowed_domains' => ['claimed.com']]]]);
        $this->actingAs($this->admin)->put(route('admin.organization.security'), $payload('claimed.com'))
             ->assertSessionHasErrors('sso.allowed_domains');

        $this->assertArrayNotHasKey('sso', $this->tenant->fresh()->settings ?? []);

        // Its own, unused domain is fine
        $this->actingAs($this->admin)->put(route('admin.organization.security'), $payload('acme-own.com'))
             ->assertSessionHas('success');
    }

    public function test_sso_cannot_clone_accounts_of_other_organizations_or_sign_in_platform_admins(): void
    {
        // An organization's IdP asserts the address of someone in another organization
        $other = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $other->id, 'email' => 'boss@victim.com']);
        $this->configureSso(['auto_provision' => true, 'allowed_domains' => ['acme.com', 'victim.com']]);
        $this->fakeIdentityProvider(['sub' => 'evil', 'email' => 'boss@victim.com']);
        $state = $this->startSso('nuevo@acme.com');
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, User::withoutGlobalScopes()->where('email', 'boss@victim.com')->count());

        // ...or the address of a platform administrator
        $this->user->forceFill(['role' => 'platform_admin'])->save();
        $this->fakeIdentityProvider([]);
        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertSessionHasErrors('email');
        $this->assertGuest();

        // "false" as a string is not a verified address
        $this->user->forceFill(['role' => 'manager'])->save();
        $this->fakeIdentityProvider(['email_verified' => 'false']);
        $state = $this->startSso();
        $this->get(route('sso.callback', ['code' => 'abc', 'state' => $state]))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_sso_handles_hostile_or_unreachable_providers(): void
    {
        $this->configureSso();

        // Endpoints that would run script in the browser or reach internal hosts
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([self::ISSUER . '/*' => Http::response([
            'issuer' => self::ISSUER, 'authorization_endpoint' => 'javascript:alert(1)//',
            'token_endpoint' => 'http://169.254.169.254/latest', 'jwks_uri' => 'https://127.0.0.1/keys',
        ])]);
        $response = $this->post(route('sso.start'), ['email' => 'ana@acme.com'], ['X-Inertia' => 'true']);
        $response->assertSessionHasErrors('email');
        $this->assertNull($response->headers->get('X-Inertia-Location'));

        // Network failure is a validation error, not a crash
        \Illuminate\Support\Facades\Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('unreachable'));
        $this->post(route('sso.start'), ['email' => 'ana@acme.com'])->assertSessionHasErrors('email');

        // Malformed callback parameters
        $this->fakeIdentityProvider([]);
        $this->startSso();
        $this->get('/sso/callback?code=abc&state[]=x')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_turning_two_factor_on_again_does_not_reset_a_working_one(): void
    {
        $secret = Totp::generateSecret();
        $this->user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['aaaaa-bbbbb']])->save();

        $this->actingAs($this->user)->post(route('two-factor.enable'), ['password' => 'password'])->assertSessionHas('error');
        $this->assertTrue($this->user->fresh()->hasTwoFactor());
        $this->assertSame($secret, $this->user->fresh()->two_factor_secret);
    }

    // -----------------------------------------------------------------------
    // Language
    // -----------------------------------------------------------------------

    public function test_language_follows_user_then_organization_then_browser(): void
    {
        $this->get('/login', ['Accept-Language' => 'es-ES,es;q=0.9'])
             ->assertInertia(fn (Assert $page) => $page->where('locale', 'es')
                 ->where('translations.Sign in', 'Iniciar sesión'));

        $this->tenant->update(['locale' => 'es']);
        $this->actingAs($this->user)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('locale', 'es'));

        $this->actingAs($this->user)->patch(route('profile.update'), [
            'name' => $this->user->name, 'email' => $this->user->email, 'locale' => 'en',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->user->fresh())->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('locale', 'en')->where('translations', []));

        // Server messages are translated too
        $this->user->update(['locale' => 'es']);
        $this->actingAs($this->user->fresh())->post(route('two-factor.enable'), ['password' => 'wrong'])
             ->assertSessionHasErrors(['password' => 'La contraseña es incorrecta.']);
    }

    public function test_emails_are_written_in_the_recipient_language(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->user->update(['locale' => 'es']);
        $this->assertSame('es', $this->user->fresh()->preferredLocale());
        $this->admin->update(['locale' => null]);
        $this->assertSame('en', $this->admin->fresh()->preferredLocale()); // organization default

        $exception = (new \App\Models\ExceptionRequest())->forceFill([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'human_readable_id' => 'AEC-2026-00099',
            'title' => 'DBA access', 'criticality' => 'high',
        ]);
        $notification = new \App\Notifications\ExceptionEvent($exception, 'approval_pending', 'Your approval is required', [
            [':name requested an access exception that is waiting for your decision.', ['name' => 'Ana']],
        ], 'Review and decide');

        // The notification system renders toMail() inside the recipient's locale
        $mail = \Illuminate\Support\Facades\App::setLocale($this->user->fresh()->preferredLocale()) ?? $notification->toMail($this->user);
        $this->assertStringContainsString('Se requiere tu aprobación', $mail->subject);
        $this->assertSame('Revisar y decidir', $mail->actionText);
        $this->assertStringContainsString('Ana ha solicitado', $mail->introLines[0]);
        $this->assertStringContainsString('riesgo ALTO', $mail->introLines[1]);
    }
}
