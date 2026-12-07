<?php

namespace App\Http\Controllers\Admin;

use App\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class VendorController extends AdminResourceController
{
    const NDA_STATUSES = ['signed', 'pending', 'expired'];

    protected function resource(): string   { return 'admin.vendors'; }
    protected function entityType(): string { return 'vendor'; }
    protected function title(): string      { return 'Vendors'; }
    protected function singular(): string   { return 'Vendor'; }
    protected function newModel(): Model    { return new Vendor(['tenant_id' => Auth::user()->tenant_id]); }

    protected function query(): Builder
    {
        return Vendor::orderBy('name');
    }

    protected function columns(): array
    {
        return [
            ['key' => 'name',            'label' => 'Name'],
            ['key' => 'contact_email',   'label' => 'Contact'],
            ['key' => 'nda_status',      'label' => 'NDA', 'type' => 'badge'],
            ['key' => 'nda_expiry_date', 'label' => 'NDA expires'],
            ['key' => 'is_active',       'label' => 'Active', 'type' => 'bool'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['key' => 'name',            'label' => 'Name',          'type' => 'text', 'required' => true],
            ['key' => 'contact_email',   'label' => 'Contact email', 'type' => 'email'],
            ['key' => 'nda_status',      'label' => 'NDA status',    'type' => 'select', 'options' => $this->options(self::NDA_STATUSES)],
            ['key' => 'nda_expiry_date', 'label' => 'NDA expiry date', 'type' => 'date'],
            ['key' => 'is_active',       'label' => 'Active (selectable in requests)', 'type' => 'checkbox'],
        ];
    }

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name'            => 'required|string|max:255',
            'contact_email'   => 'nullable|email|max:255',
            'nda_status'      => ['nullable', Rule::in(self::NDA_STATUSES)],
            'nda_expiry_date' => 'nullable|date',
            'is_active'       => 'boolean',
        ];
    }

    protected function fill(Model $model, array $data): void
    {
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $model->fill($data);
    }

    protected function display(Model $model): array
    {
        return [
            'name'            => $model->name,
            'contact_email'   => $model->contact_email,
            'nda_status'      => $model->nda_status,
            'nda_expiry_date' => $model->nda_expiry_date?->toDateString(),
            'is_active'       => (bool) $model->is_active,
        ];
    }

    protected function values(Model $model): array
    {
        return [
            'name'            => $model->name,
            'contact_email'   => $model->contact_email,
            'nda_status'      => $model->nda_status,
            'nda_expiry_date' => $model->nda_expiry_date?->toDateString(),
            'is_active'       => (bool) $model->is_active,
        ];
    }
}
