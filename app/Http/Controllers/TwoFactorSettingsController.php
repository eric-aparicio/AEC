<?php

namespace App\Http\Controllers;

use App\Exceptions\WorkflowException;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Enabling, confirming and disabling two-factor sign-in from the profile.
 */
class TwoFactorSettingsController extends Controller
{
    /** Starts enrolment: a new secret that must be confirmed with a code */
    public function enable(Request $request)
    {
        $request->validate(['password' => 'required|current_password']);
        // Re-enrolling would silently turn off a working second factor (and
        // skip the organization's requirement checked in disable())
        if ($request->user()->hasTwoFactor()) {
            throw new WorkflowException(__('Two-factor sign-in is already on. Turn it off first to set it up again.'));
        }

        $request->user()->forceFill([
            'two_factor_secret'         => Totp::generateSecret(),
            'two_factor_confirmed_at'   => null,
            'two_factor_recovery_codes' => null,
        ])->save();

        return back()->with('success', __('Scan the QR code with your authenticator app and enter the code to finish.'));
    }

    public function confirm(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $user = $request->user();

        if (! $user->two_factor_secret || $user->two_factor_confirmed_at) {
            throw new WorkflowException(__('Start two-factor setup first.'));
        }
        if (Totp::verify($user->two_factor_secret, $request->input('code')) === null) {
            throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
        }

        $codes = User::newRecoveryCodes();
        $user->forceFill([
            'two_factor_confirmed_at'   => now(),
            'two_factor_recovery_codes' => $codes,
        ])->save();
        $this->audit($user, 'two_factor_enabled');

        return back()
            ->with('success', __('Two-factor sign-in is on.'))
            ->with('recoveryCodes', $codes);
    }

    public function regenerateRecoveryCodes(Request $request)
    {
        $request->validate(['password' => 'required|current_password']);
        $user = $request->user();
        if (! $user->hasTwoFactor()) {
            throw new WorkflowException(__('Two-factor sign-in is not enabled.'));
        }

        $codes = User::newRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();
        $this->audit($user, 'recovery_codes_regenerated');

        return back()->with('success', __('New recovery codes generated.'))->with('recoveryCodes', $codes);
    }

    public function disable(Request $request)
    {
        $request->validate(['password' => 'required|current_password']);
        $user = $request->user();

        if ($user->hasTwoFactor() && ($user->tenant->settings['require_two_factor'] ?? false)) {
            throw new WorkflowException(__('Your organization requires two-factor sign-in.'));
        }

        $wasEnabled = $user->hasTwoFactor();
        $user->forceFill([
            'two_factor_secret'         => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_recovery_codes' => null,
        ])->save();
        if ($wasEnabled) {
            $this->audit($user, 'two_factor_disabled');
        }

        return back()->with('success', __('Two-factor sign-in is off.'));
    }

    protected function audit(User $user, string $action): void
    {
        AuditLog::record(
            tenantId:   $user->tenant_id,
            entityType: 'user',
            entityId:   $user->id,
            action:     $action,
            actorId:    $user->id,
        );
    }
}
