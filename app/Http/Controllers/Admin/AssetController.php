<?php

namespace App\Http\Controllers\Admin;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AssetController extends AdminResourceController
{
    const TYPES = ['system', 'application', 'server', 'database', 'policy', 'control', 'service_account', 'codebase'];
    const CRITICALITY = ['low', 'medium', 'high', 'critical'];
    const ENVIRONMENTS = ['prod', 'pre', 'qa', 'dev'];
    // Drives the data-sensitivity factor of the risk score
    const DATA_CLASSES = ['public', 'internal', 'confidential', 'pii', 'financial', 'phi'];

    protected function resource(): string   { return 'admin.assets'; }
    protected function entityType(): string { return 'asset'; }
    protected function title(): string      { return 'Assets'; }
    protected function singular(): string   { return 'Asset'; }
    protected function newModel(): Model    { return new Asset(['tenant_id' => Auth::user()->tenant_id]); }

    protected function query(): Builder
    {
        return Asset::with('owner')->orderBy('name');
    }

    protected function columns(): array
    {
        return [
            ['key' => 'name',                'label' => 'Name'],
            ['key' => 'type',                'label' => 'Type', 'type' => 'badge'],
            ['key' => 'environment',         'label' => 'Env', 'type' => 'badge'],
            ['key' => 'criticality',         'label' => 'Criticality', 'type' => 'badge'],
            ['key' => 'data_classification', 'label' => 'Data'],
            ['key' => 'owner',               'label' => 'Owner'],
            ['key' => 'is_active',           'label' => 'Active', 'type' => 'bool'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['key' => 'name',                'label' => 'Name',        'type' => 'text', 'required' => true],
            ['key' => 'type',                'label' => 'Type',        'type' => 'select', 'required' => true, 'options' => $this->options(self::TYPES)],
            ['key' => 'description',         'label' => 'Description', 'type' => 'textarea'],
            ['key' => 'environment',         'label' => 'Environment', 'type' => 'select', 'required' => true, 'options' => $this->options(self::ENVIRONMENTS)],
            ['key' => 'criticality',         'label' => 'Criticality', 'type' => 'select', 'required' => true, 'options' => $this->options(self::CRITICALITY)],
            ['key' => 'data_classification', 'label' => 'Data classification', 'type' => 'select', 'required' => true, 'options' => $this->options(self::DATA_CLASSES),
                'help' => 'Feeds the data-sensitivity part of the risk score.'],
            ['key' => 'owner_id',            'label' => 'Owner (approves high-risk requests)', 'type' => 'select', 'options' => $this->userOptions()],
            ['key' => 'external_id',         'label' => 'External ID (CMDB)', 'type' => 'text'],
            ['key' => 'is_active',           'label' => 'Active (selectable in requests)', 'type' => 'checkbox'],
        ];
    }

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name'                => 'required|string|max:255',
            'type'                => ['required', Rule::in(self::TYPES)],
            'description'         => 'nullable|string|max:5000',
            'environment'         => ['required', Rule::in(self::ENVIRONMENTS)],
            'criticality'         => ['required', Rule::in(self::CRITICALITY)],
            'data_classification' => ['required', Rule::in(self::DATA_CLASSES)],
            'owner_id'            => ['nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', Auth::user()->tenant_id)->whereNull('deleted_at')],
            'external_id'         => 'nullable|string|max:255',
            'is_active'           => 'boolean',
        ];
    }

    protected function fill(Model $model, array $data): void
    {
        $attributes = $model->getAttribute('attributes') ?? [];
        $attributes['data_classification'] = $data['data_classification'];
        unset($data['data_classification']);

        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $model->fill($data);
        $model->setAttribute('attributes', $attributes);
    }

    protected function display(Model $model): array
    {
        return [
            'name'                => $model->name,
            'type'                => str_replace('_', ' ', $model->type),
            'environment'         => strtoupper($model->environment),
            'criticality'         => $model->criticality,
            'data_classification' => strtoupper($model->getAttribute('attributes')['data_classification'] ?? 'internal'),
            'owner'               => $model->owner?->name,
            'is_active'           => (bool) $model->is_active,
        ];
    }

    protected function values(Model $model): array
    {
        return [
            'name'                => $model->name,
            'type'                => $model->type,
            'description'         => $model->description,
            'environment'         => $model->environment,
            'criticality'         => $model->criticality,
            'data_classification' => $model->getAttribute('attributes')['data_classification'] ?? 'internal',
            'owner_id'            => $model->owner_id,
            'external_id'         => $model->external_id,
            'is_active'           => (bool) $model->is_active,
        ];
    }
}
