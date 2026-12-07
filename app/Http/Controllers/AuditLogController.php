<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AuditLogController extends Controller
{
    /**
     * GET /audit - Audit portal (Auditor role and above)
     * Cursor-based pagination for performance on large datasets.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // Only auditors, security reviewers, tenant admins and platform admins
        abort_unless(
            $user->hasRole('auditor', 'security_reviewer', 'tenant_admin', 'platform_admin'),
            403,
            'Access to audit portal requires Auditor role or above.'
        );

        $query = AuditLog::with('actor')
                          ->orderBy('id', 'desc');

        // Filters
        if ($request->filled('entity_type')) {
            $query->where('entity_type', $request->entity_type);
        }
        if ($request->filled('action')) {
            $query->where('action', 'like', "%{$request->action}%");
        }
        if ($request->filled('actor_id')) {
            $query->where('actor_id', $request->actor_id);
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->to);
        }
        if ($request->filled('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }

        // Cursor-based pagination (no OFFSET for large tables)
        $cursor = $request->get('cursor');
        if ($cursor) {
            $query->where('id', '<', (int) $cursor);
        }

        $logs       = $query->limit(50)->get();
        // Only offer a next page when this one is full
        $nextCursor = $logs->count() === 50 ? $logs->last()->id : null;

        return Inertia::render('Audit/Index', [
            'logs'       => $logs,
            'nextCursor' => $nextCursor,
            'filters'    => $request->only(['entity_type', 'action', 'actor_id', 'from', 'to', 'entity_id']),
            'chain'      => AuditLog::verifyChain($user->tenant_id),
        ]);
    }

    /**
     * GET /audit/export - CSV export of filtered audit logs
     */
    public function export(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->hasRole('auditor', 'security_reviewer', 'tenant_admin', 'platform_admin'), 403);

        $query = AuditLog::with('actor')->orderBy('id', 'asc');

        // Apply same filters as index
        if ($request->filled('from')) $query->where('created_at', '>=', $request->from);
        if ($request->filled('to'))   $query->where('created_at', '<=', $request->to);
        if ($request->filled('entity_type')) $query->where('entity_type', $request->entity_type);
        if ($request->filled('action'))      $query->where('action', 'like', '%' . $request->action . '%');
        if ($request->filled('actor_id'))    $query->where('actor_id', $request->actor_id);
        if ($request->filled('entity_id'))   $query->where('entity_id', $request->entity_id);

        $logs = $query->get();

        // Log the export itself
        AuditLog::record(
            tenantId:   $user->tenant_id,
            entityType: 'audit_log',
            entityId:   $user->tenant_id,
            action:     'export_generated',
            actorId:    $user->id,
            newValue:   ['filters' => $request->all(), 'record_count' => $logs->count()],
        );

        $filename = 'aec-audit-export-' . now()->format('Ymd-His') . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($logs) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['id', 'tenant_id', 'entity_type', 'entity_id', 'action', 'actor', 'actor_ip', 'old_value', 'new_value', 'hash', 'created_at']);

            foreach ($logs as $log) {
                fputcsv($handle, [
                    $log->id,
                    $log->tenant_id,
                    $log->entity_type,
                    $log->entity_id,
                    $log->action,
                    $log->actor?->name ?? 'system',
                    $log->actor_ip,
                    json_encode($log->old_value),
                    json_encode($log->new_value),
                    $log->hash,
                    $log->created_at->toISOString(),
                ]);
            }
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }
}
