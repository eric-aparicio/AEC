<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use App\Http\Controllers\Auth\SsoController;
use Inertia\Inertia;

/**
 * Organization-wide settings editable by the tenant admin. Plan limits are
 * read-only here (managed by the platform administrator).
 */
class OrganizationController extends Controller
{
    const PUBLIC_MAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'hotmail.es', 'live.com', 'msn.com',
        'yahoo.com', 'yahoo.es', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.es',
    ];

    const EDITABLE = ['name', 'locale', 'timezone', 'max_extensions_default', 'periodic_review_days', 'data_retention_years'];

    public function edit()
    {
        $tenant = Auth::user()->tenant;

        $sso = $tenant->settings['sso'] ?? [];

        return Inertia::render('Admin/Organization', [
            'organization' => $tenant->only([...self::EDITABLE, 'plan', 'max_users', 'max_active_exceptions', 'max_approval_rules']),
            'security'     => [
                'require_two_factor' => (bool) ($tenant->settings['require_two_factor'] ?? false),
                'sso' => [
                    'enabled'         => (bool) ($sso['enabled'] ?? false),
                    'issuer'          => $sso['issuer'] ?? '',
                    'client_id'       => $sso['client_id'] ?? '',
                    'has_secret'      => ! empty($sso['client_secret']),
                    'allowed_domains' => implode(', ', $sso['allowed_domains'] ?? []),
                    'auto_provision'  => (bool) ($sso['auto_provision'] ?? false),
                    'enforce'         => (bool) ($sso['enforce'] ?? false),
                ],
                'redirect_uri' => route('sso.callback'),
                'users_without_2fa' => User::where('is_active', true)->whereNull('two_factor_confirmed_at')->count(),
            ],
            'usage'        => [
                'users'      => User::count(),
                'open'       => ExceptionRequest::whereNotIn('state', ['closed', 'rejected', 'revoked', 'archived', 'expired'])->count(),
                'rules'      => ApprovalRule::count(),
            ],
            'timezones'    => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'name'                   => 'required|string|max:255',
            'locale'                 => ['required', Rule::in(array_keys(\App\Http\Middleware\SetLocale::SUPPORTED))],
            'timezone'               => ['required', Rule::in(\DateTimeZone::listIdentifiers())],
            'max_extensions_default' => 'required|integer|min:0|max:10',
            // 0 disables periodic reviews
            'periodic_review_days'   => 'required|integer|min:0|max:365',
            'data_retention_years'   => 'required|integer|min:1|max:20',
        ]);

        $tenant = Auth::user()->tenant;
        $old    = $tenant->only(self::EDITABLE);
        $tenant->update($data);

        AuditLog::record(
            tenantId:   $tenant->id,
            entityType: 'tenant',
            entityId:   $tenant->id,
            action:     'settings_updated',
            actorId:    Auth::id(),
            oldValue:   $old,
            newValue:   $tenant->only(self::EDITABLE),
        );

        return back()->with('success', __('Organization settings saved.'));
    }

    /** PUT /admin/organization/security: two-factor policy and single sign-on */
    public function updateSecurity(Request $request)
    {
        $data = $request->validate([
            'require_two_factor'  => 'boolean',
            'sso.enabled'         => 'boolean',
            'sso.issuer'          => 'nullable|required_if:sso.enabled,true|url:https|max:255',
            'sso.client_id'       => 'nullable|required_if:sso.enabled,true|string|max:255',
            'sso.client_secret'   => 'nullable|string|max:1000',
            'sso.allowed_domains' => 'nullable|string|max:1000',
            'sso.auto_provision'  => 'boolean',
            'sso.enforce'         => 'boolean',
        ]);

        $tenant   = Auth::user()->tenant;
        $settings = $tenant->settings ?? [];
        $old      = $this->publicSecurity($settings);
        $current  = $settings['sso'] ?? [];
        $input    = $data['sso'] ?? [];

        $domains = collect(preg_split('/[\s,;]+/', Str::lower((string) ($input['allowed_domains'] ?? ''))))
            ->filter()->map(fn ($d) => ltrim($d, '@'))->unique()->values();
        foreach ($domains as $domain) {
            if (! preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain)) {
                throw ValidationException::withMessages(['sso.allowed_domains' => __('":domain" is not a valid domain.', ['domain' => $domain])]);
            }
            // Domains route new users to an organization: never one that is
            // public or that already belongs to another organization.
            if (in_array($domain, self::PUBLIC_MAIL_DOMAINS, true) || $this->domainBelongsElsewhere($domain, $tenant->id)) {
                throw ValidationException::withMessages(['sso.allowed_domains' => __('The domain ":domain" cannot be used by this organization.', ['domain' => $domain])]);
            }
        }

        $sso = [
            'enabled'         => (bool) ($input['enabled'] ?? false),
            'issuer'          => $input['issuer'] ?? null,
            'client_id'       => $input['client_id'] ?? null,
            // Blank keeps the stored secret
            'client_secret'   => filled($input['client_secret'] ?? null) ? Crypt::encryptString($input['client_secret']) : ($current['client_secret'] ?? null),
            'allowed_domains' => $domains->all(),
            'auto_provision'  => (bool) ($input['auto_provision'] ?? false),
            'enforce'         => (bool) ($input['enforce'] ?? false),
        ];

        if ($sso['auto_provision'] && $domains->isEmpty()) {
            throw ValidationException::withMessages(['sso.allowed_domains' => __('List the e-mail domains allowed to join automatically.')]);
        }
        if ($sso['enabled']) {
            try {
                Cache::forget('sso-discovery:' . md5(rtrim($sso['issuer'], '/') . '/.well-known/openid-configuration'));
                SsoController::discovery($sso['issuer']);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['sso.issuer' => $e->getMessage()]);
            }
        }

        $settings['require_two_factor'] = (bool) ($data['require_two_factor'] ?? false);
        $settings['sso'] = $sso;
        $tenant->update(['settings' => $settings]);

        AuditLog::record(
            tenantId:   $tenant->id,
            entityType: 'tenant',
            entityId:   $tenant->id,
            action:     'security_settings_updated',
            actorId:    Auth::id(),
            oldValue:   $old,
            newValue:   $this->publicSecurity($settings),
        );

        return back()->with('success', __('Security settings saved.'));
    }

    /** Security settings without the client secret, for the audit log */
    protected function domainBelongsElsewhere(string $domain, string $tenantId): bool
    {
        $usedByUsers = User::withoutGlobalScopes()
            ->where('tenant_id', '!=', $tenantId)
            ->whereRaw('LOWER(email) LIKE ?', ['%@' . $domain])
            ->exists();

        return $usedByUsers || Tenant::whereKeyNot($tenantId)->whereNotNull('settings')->get()
            ->contains(fn (Tenant $t) => in_array($domain, $t->settings['sso']['allowed_domains'] ?? [], true));
    }

    protected function publicSecurity(array $settings): array
    {
        $sso = $settings['sso'] ?? [];
        unset($sso['client_secret']);

        return ['require_two_factor' => (bool) ($settings['require_two_factor'] ?? false), 'sso' => $sso];
    }
}
