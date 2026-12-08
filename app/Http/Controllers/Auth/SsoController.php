<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Single sign-on with any OpenID Connect provider (Microsoft Entra ID,
 * Google Workspace, Okta, Auth0, Keycloak…), configured per organization.
 *
 * Authorization-code flow with PKCE, state and nonce; the ID token signature
 * is verified against the provider's published keys (JWKS).
 */
class SsoController extends Controller
{
    /** POST /sso {email}: find the organization and go to its provider */
    public function start(Request $request)
    {
        $data   = $request->validate(['email' => 'required|email']);
        $email  = Str::lower($data['email']);
        $tenant = self::tenantForEmail($email);

        if (! $tenant) {
            throw ValidationException::withMessages([
                'email' => __('Single sign-on is not configured for this e-mail address.'),
            ]);
        }

        $sso = $tenant->settings['sso'];
        try {
            $discovery = self::discovery($sso['issuer']);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }
        $state     = Str::random(40);
        $nonce     = Str::random(40);
        $verifier  = Str::random(64);

        $request->session()->put('sso', [
            'tenant_id' => $tenant->id,
            'state'     => $state,
            'nonce'     => $nonce,
            'verifier'  => $verifier,
            'expires'   => now()->addMinutes(10)->timestamp,
        ]);

        $url = $discovery['authorization_endpoint'] . '?' . http_build_query([
            'response_type'         => 'code',
            'client_id'             => $sso['client_id'],
            'redirect_uri'          => route('sso.callback'),
            'scope'                 => 'openid email profile',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'login_hint'            => $email,
        ]);

        return Inertia::location($url);
    }

    /** GET /sso/callback?code&state */
    public function callback(Request $request)
    {
        $pending = $request->session()->pull('sso');
        // Query values may arrive as arrays (?state[]=x): treat them as missing
        $query = fn (string $key) => is_string($v = $request->query($key)) ? $v : '';

        try {
            if (! $pending || $pending['expires'] < now()->timestamp
                || ! hash_equals($pending['state'], $query('state'))) {
                throw new \RuntimeException(__('The sign-in request expired or is invalid. Please try again.'));
            }
            if ($request->filled('error')) {
                throw new \RuntimeException(__('The identity provider refused the sign-in: :error', [
                    'error' => Str::limit($query('error_description') ?: $query('error'), 200),
                ]));
            }

            $tenant = Tenant::where('is_active', true)->findOrFail($pending['tenant_id']);
            $sso    = $tenant->settings['sso'] ?? [];
            if (! ($sso['enabled'] ?? false)) {
                throw new \RuntimeException(__('Single sign-on is disabled for your organization.'));
            }

            $claims = $this->exchangeCode($sso, $query('code'), $pending);
            $user   = $this->resolveUser($tenant, $sso, $claims);
        } catch (\RuntimeException $e) {
            return redirect()->route('login')->withErrors(['email' => $e->getMessage()]);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.via_sso', true);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    // -----------------------------------------------------------------------

    protected function exchangeCode(array $sso, string $code, array $pending): array
    {
        $discovery = self::discovery($sso['issuer']);

        try {
            $response = Http::asForm()->acceptJson()->timeout(10)->post($discovery['token_endpoint'], [
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'redirect_uri'  => route('sso.callback'),
                'client_id'     => $sso['client_id'],
                'client_secret' => isset($sso['client_secret']) ? Crypt::decryptString($sso['client_secret']) : null,
                'code_verifier' => $pending['verifier'],
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Contracts\Encryption\DecryptException) {
            throw new \RuntimeException(__('Could not reach the identity provider.'));
        }

        $idToken = $response->json('id_token');
        if (! $response->successful() || ! $idToken) {
            throw new \RuntimeException(__('The identity provider did not return a valid token.'));
        }

        try {
            $jwks   = Cache::remember('sso-jwks:' . md5($discovery['jwks_uri']), 3600,
                fn () => Http::timeout(10)->get($discovery['jwks_uri'])->throw()->json());
            JWT::$leeway = 60;
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet($jwks, 'RS256'));
        } catch (\Throwable $e) {
            Cache::forget('sso-jwks:' . md5($discovery['jwks_uri'])); // keys may have rotated
            throw new \RuntimeException(__('The identity token could not be verified.'));
        }

        $audiences = (array) ($claims['aud'] ?? []);
        if (($claims['iss'] ?? null) !== $discovery['issuer']
            || ! in_array($sso['client_id'], $audiences, true)
            || ! hash_equals($pending['nonce'], (string) ($claims['nonce'] ?? ''))) {
            throw new \RuntimeException(__('The identity token could not be verified.'));
        }

        return $claims;
    }

    protected function resolveUser(Tenant $tenant, array $sso, array $claims): User
    {
        $email    = $claims['email'] ?? $claims['preferred_username'] ?? $claims['upn'] ?? '';
        $email    = is_string($email) ? Str::lower($email) : '';
        $sub      = is_scalar($claims['sub'] ?? null) ? (string) $claims['sub'] : '';
        // Some providers send the flag as a string
        $verified = $claims['email_verified'] ?? true;
        $verified = is_string($verified) ? filter_var($verified, FILTER_VALIDATE_BOOLEAN) : (bool) $verified;

        if (! $sub || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! $verified) {
            throw new \RuntimeException(__('Your identity provider did not share a verified e-mail address.'));
        }

        $users = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('deleted_at');
        $user  = (clone $users)->where('external_id', $sub)->first()
              ?? (clone $users)->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user) {
            // Platform administrators span all organizations: an organization's
            // identity provider must never be able to sign one in
            if ($user->isPlatformAdmin()) {
                throw new \RuntimeException(__('This account cannot use single sign-on.'));
            }
            if (! $user->is_active) {
                throw new \RuntimeException(__('Your account has been deactivated.'));
            }
            if (! $user->external_id) {
                $user->forceFill(['external_id' => $sub])->save();
            } elseif ($user->external_id !== $sub) {
                throw new \RuntimeException(__('This account is linked to a different identity.'));
            }

            return $user;
        }

        $domain = Str::after($email, '@');
        if (! ($sso['auto_provision'] ?? false) || ! in_array($domain, $sso['allowed_domains'] ?? [], true)) {
            throw new \RuntimeException(__('You do not have an account in this organization. Ask your administrator to invite you.'));
        }
        // E-mail addresses are unique across organizations (as in sign-up and
        // user administration): another organization's IdP cannot clone one
        if (User::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw new \RuntimeException(__('This e-mail address already belongs to another account.'));
        }
        if ($tenant->max_users && (clone $users)->where('is_active', true)->count() >= $tenant->max_users) {
            throw new \RuntimeException(__('Your organization has reached its user limit.'));
        }

        $user = User::withoutGlobalScopes()->create([
            'tenant_id'   => $tenant->id,
            'name'        => Str::limit((string) ($claims['name'] ?? Str::before($email, '@')), 255, ''),
            'email'       => $email,
            'password'    => Str::password(40),
            'role'        => User::ROLE_REQUESTER,
            'external_id' => $sub,
            'is_active'   => true,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        AuditLog::record(
            tenantId:   $tenant->id,
            entityType: 'user',
            entityId:   $user->id,
            action:     'sso_provisioned',
            actorId:    $user->id,
            newValue:   ['email' => $email, 'role' => User::ROLE_REQUESTER],
        );

        return $user;
    }

    // -----------------------------------------------------------------------

    public static function tenantForEmail(string $email): ?Tenant
    {
        $existing = User::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->whereNull('deleted_at')->first();
        $domain   = Str::after(Str::lower($email), '@');

        $candidates = $existing
            ? Tenant::whereKey($existing->tenant_id)->get()
            : Tenant::whereNotNull('settings')->get()
                ->filter(fn (Tenant $t) => in_array($domain, $t->settings['sso']['allowed_domains'] ?? [], true));

        return $candidates->first(fn (Tenant $t) => $t->is_active && ($t->settings['sso']['enabled'] ?? false));
    }

    /** OpenID provider metadata, cached for an hour */
    public static function discovery(string $issuer): array
    {
        $url = rtrim($issuer, '/') . '/.well-known/openid-configuration';

        $config = Cache::remember('sso-discovery:' . md5($url), 3600, function () use ($url) {
            try {
                $response = Http::timeout(10)->acceptJson()->get($url);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                throw new \RuntimeException(__('Could not reach the identity provider.'));
            }
            if (! $response->successful()) {
                throw new \RuntimeException(__('Could not reach the identity provider.'));
            }

            return $response->json();
        });

        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            // The endpoints are fetched by the server (token, keys) or sent to the
            // browser (authorization): only public https URLs, never javascript:
            // or internal addresses
            if (empty($config[$key]) || ! is_string($config[$key])
                || ($key !== 'issuer' && ! self::isPublicHttpsUrl($config[$key]))) {
                Cache::forget('sso-discovery:' . md5($url));
                throw new \RuntimeException(__('The identity provider configuration is incomplete.'));
            }
        }

        return $config;
    }

    protected static function isPublicHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host  = strtolower(trim($parts['host'] ?? '', '[]'));
        if (($parts['scheme'] ?? null) !== 'https' || $host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        // IP literals must be public (host names are left to network egress rules)
        return ! filter_var($host, FILTER_VALIDATE_IP)
            || (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
