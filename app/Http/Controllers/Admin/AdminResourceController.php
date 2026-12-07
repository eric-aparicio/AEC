<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Base for the tenant administration screens (users, assets, vendors,
 * business units). Every screen is rendered by the generic Admin/Resource
 * page from the column/field configuration returned here.
 *
 * Models are tenant-scoped by the global TenantScope, so route-model binding
 * and queries never reach another organization's records.
 */
abstract class AdminResourceController extends Controller
{
    /** Route name prefix, e.g. "admin.users" */
    abstract protected function resource(): string;

    /** Audit entity type, e.g. "user" */
    abstract protected function entityType(): string;

    abstract protected function title(): string;

    abstract protected function singular(): string;

    abstract protected function query(): Builder;

    /** [['key' => ..., 'label' => ..., 'type' => 'text|badge|bool']] */
    abstract protected function columns(): array;

    /** [['key', 'label', 'type' => text|email|password|select|textarea|checkbox|date, 'options', 'required', 'createOnly']] */
    abstract protected function fields(): array;

    abstract protected function rules(Request $request, ?Model $model): array;

    /** Values shown in the table, keyed by column key */
    abstract protected function display(Model $model): array;

    /** Values used to prefill the edit form, keyed by field key */
    abstract protected function values(Model $model): array;

    abstract protected function newModel(): Model;

    /** Hook to map validated data to model attributes */
    protected function fill(Model $model, array $data): void
    {
        $model->fill($data);
    }

    /** Hook for extra business rules; throw WorkflowException to refuse */
    protected function guard(Request $request, ?Model $model, array $data): void
    {
    }

    protected function canCreate(): bool
    {
        return true;
    }

    /** Attributes never written to the audit log */
    protected function hiddenFromAudit(): array
    {
        return ['password', 'remember_token'];
    }

    public function index(): Response
    {
        $columns = $this->columns();
        $badges  = collect($columns)->where('type', 'badge')->pluck('key')->all();

        $rows = $this->query()->get()->map(function (Model $m) use ($badges) {
            $display = $this->display($m);
            // Enum values shown as badges (roles, plans, types…) are translated
            foreach ($badges as $key) {
                if (is_string($display[$key] ?? null) && $display[$key] !== '') {
                    $display[$key] = self::label($display[$key]);
                }
            }

            return ['id' => $m->getKey(), 'display' => $display, 'values' => $this->values($m)];
        });

        // Labels are written in English in the subclasses and translated here
        $translate = fn (array $items) => array_map(function (array $item) {
            foreach (['label', 'help'] as $key) {
                if (isset($item[$key])) {
                    $item[$key] = __($item[$key]);
                }
            }

            return $item;
        }, $items);

        return Inertia::render('Admin/Resource', [
            'title'    => __($this->title()),
            'singular' => __($this->singular()),
            'resource' => $this->resource(),
            'columns'  => $translate($columns),
            'fields'   => $translate($this->fields()),
            'rows'     => $rows,
            'canCreate'=> $this->canCreate(),
        ]);
    }

    public function store(Request $request)
    {
        $data  = $request->validate($this->rules($request, null));
        $model = $this->newModel();
        $this->guard($request, null, $data);

        DB::transaction(function () use ($model, $data) {
            $this->fill($model, $data);
            $model->save();
            $this->audit($model, 'created', null, $this->auditable($model->getAttributes()));
        });

        return back()->with('success', __(':item created.', ['item' => __($this->singular())]));
    }

    public function update(Request $request, string $id)
    {
        $model = $this->query()->findOrFail($id);
        $data  = $request->validate($this->rules($request, $model));
        $this->guard($request, $model, $data);

        DB::transaction(function () use ($model, $data) {
            $before = $model->getAttributes();
            $this->fill($model, $data);
            $changes = $model->getDirty();
            if (empty($changes)) {
                return;
            }
            $model->save();
            $this->audit(
                $model,
                'updated',
                $this->auditable(array_intersect_key($before, $changes)),
                $this->auditable($changes)
            );
        });

        return back()->with('success', __(':item updated.', ['item' => __($this->singular())]));
    }

    protected function auditable(array $attributes): array
    {
        $attributes = array_diff_key($attributes, array_flip($this->hiddenFromAudit()));

        // JSON columns come back as strings from getAttributes(): decode them
        return array_map(
            fn ($v) => is_string($v) && str_starts_with($v, '{') ? (json_decode($v, true) ?? $v) : $v,
            $attributes
        );
    }

    protected function audit(Model $model, string $action, ?array $old, ?array $new): void
    {
        /** @var User $actor */
        $actor = Auth::user();

        AuditLog::record(
            tenantId:   $actor->tenant_id,
            entityType: $this->entityType(),
            entityId:   $model->getKey(),
            action:     $action,
            actorId:    $actor->id,
            oldValue:   $old,
            newValue:   $new,
        );
    }

    /** [['value' => id, 'label' => name]] for active users of the tenant */
    protected function userOptions(array $roles = []): array
    {
        return User::where('is_active', true)
            ->when($roles, fn ($q) => $q->whereIn('role', $roles))
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u) => ['value' => $u->id, 'label' => "{$u->name} (" . self::label($u->role) . ')'])
            ->all();
    }

    /** "security_reviewer" → "Security reviewer", translated */
    public static function label(string $value): string
    {
        return __(ucfirst(str_replace('_', ' ', $value)));
    }

    protected function options(array $values): array
    {
        return array_map(
            fn ($v) => ['value' => $v, 'label' => self::label($v)],
            $values
        );
    }
}
