<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * GDPR data minimisation.
 *
 * - Finished exceptions older than the tenant's data_retention_years get their
 *   free-text fields redacted and their attachments deleted.
 * - Accounts deleted more than 30 days ago are pseudonymized.
 *
 * Identifiers, dates, states and risk data are kept (compliance evidence).
 * The audit log itself is never modified: it is append-only and hash-chained.
 */
class ApplyDataRetention extends Command
{
    protected $signature = 'aec:retention {--dry-run : Only report what would be anonymized}';

    protected $description = 'Anonymize finished exceptions past the retention period and pseudonymize deleted users';

    const REDACTED = '[anonymized]';
    const FINISHED = [
        ExceptionRequest::STATE_CLOSED, ExceptionRequest::STATE_REJECTED,
        ExceptionRequest::STATE_REVOKED, ExceptionRequest::STATE_ARCHIVED,
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $exceptions = 0;

        foreach (Tenant::all() as $tenant) {
            $cutoff = now()->subYears(max(1, (int) $tenant->data_retention_years));

            $due = ExceptionRequest::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->whereIn('state', self::FINISHED)
                ->whereNull('anonymized_at')
                ->where('updated_at', '<', $cutoff)
                ->get();

            foreach ($due as $exception) {
                $exceptions++;
                if (! $dry) {
                    $this->anonymize($exception);
                }
            }
        }

        $users = User::withoutGlobalScopes()
            ->onlyTrashed()
            ->where('deleted_at', '<', now()->subDays(30))
            ->where('email', 'not like', '%@deleted.invalid')
            ->get();

        if (! $dry) {
            $users->each(fn (User $u) => $this->pseudonymize($u));
        }

        $verb = $dry ? 'Would anonymize' : 'Anonymized';
        $this->info("{$verb} {$exceptions} exceptions and {$users->count()} deleted users.");

        return self::SUCCESS;
    }

    protected function anonymize(ExceptionRequest $exception): void
    {
        $files = [];

        DB::transaction(function () use ($exception, &$files) {
            $exception->forceFill([
                'business_justification'  => self::REDACTED,
                'technical_justification' => $exception->technical_justification ? self::REDACTED : null,
                'closure_evidence'        => $exception->closure_evidence ? self::REDACTED : null,
                'revoked_reason'          => $exception->revoked_reason ? self::REDACTED : null,
                'risk_override_reason'    => $exception->risk_override_reason ? self::REDACTED : null,
                'watchers'                => [],
                'anonymized_at'           => now(),
            ])->saveQuietly(); // keep updated_at meaningful for retention

            $exception->extensionRequests()->update(['reason' => self::REDACTED, 'risk_delta_justification' => null]);
            $exception->approvalSteps()->whereNotNull('comment')->update(['comment' => self::REDACTED]);

            foreach (Attachment::withoutGlobalScopes()->where('exception_request_id', $exception->id)->get() as $attachment) {
                $files[] = $attachment->disk_path;
                $attachment->delete();
            }

            AuditLog::record(
                tenantId:   $exception->tenant_id,
                entityType: 'exception_request',
                entityId:   $exception->id,
                action:     'anonymized',
                actorId:    null, // system
                newValue:   ['reason' => 'Data retention period expired', 'attachments_deleted' => count($files)],
            );
        });

        // Files are removed only once the database change is committed
        Storage::disk('local')->delete($files);
    }

    protected function pseudonymize(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->forceFill([
                'name'           => 'Deleted user',
                'email'          => "deleted-{$user->id}@deleted.invalid",
                'password'       => null,
                'external_id'    => null,
                'avatar_url'     => null,
                'department'     => null,
                'last_login_ip'  => null,
                'remember_token' => null,
            ])->saveQuietly();

            AuditLog::record(
                tenantId:   $user->tenant_id,
                entityType: 'user',
                entityId:   $user->id,
                action:     'pseudonymized',
                actorId:    null,
                newValue:   ['reason' => 'Account deleted more than 30 days ago'],
            );
        });
    }
}
