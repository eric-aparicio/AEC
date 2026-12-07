<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Organization-wide settings editable by the tenant admin. Plan limits are
 * read-only here (managed by the platform administrator).
 */
class OrganizationController extends Controller
{
    const EDITABLE = ['name', 'timezone', 'max_extensions_default', 'periodic_review_days', 'data_retention_years'];

    public function edit()
    {
        $tenant = Auth::user()->tenant;

        return Inertia::render('Admin/Organization', [
            'organization' => $tenant->only([...self::EDITABLE, 'plan', 'max_users', 'max_active_exceptions', 'max_approval_rules']),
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

        return back()->with('success', 'Organization settings saved.');
    }
}
