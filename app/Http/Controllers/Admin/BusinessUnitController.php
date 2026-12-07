<?php

namespace App\Http\Controllers\Admin;

use App\Models\BusinessUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class BusinessUnitController extends AdminResourceController
{
    protected function resource(): string   { return 'admin.business-units'; }
    protected function entityType(): string { return 'business_unit'; }
    protected function title(): string      { return 'Business Units'; }
    protected function singular(): string   { return 'Business unit'; }
    protected function newModel(): Model    { return new BusinessUnit(['tenant_id' => Auth::user()->tenant_id]); }

    protected function query(): Builder
    {
        return BusinessUnit::with('head')->orderBy('name');
    }

    protected function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'code', 'label' => 'Code', 'type' => 'badge'],
            ['key' => 'head', 'label' => 'Head'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['key' => 'name',         'label' => 'Name', 'type' => 'text', 'required' => true],
            ['key' => 'code',         'label' => 'Code', 'type' => 'text'],
            ['key' => 'head_user_id', 'label' => 'Head', 'type' => 'select', 'options' => $this->userOptions()],
        ];
    }

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name'         => 'required|string|max:255',
            'code'         => 'nullable|string|max:50',
            'head_user_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', Auth::user()->tenant_id)->whereNull('deleted_at')],
        ];
    }

    protected function display(Model $model): array
    {
        return ['name' => $model->name, 'code' => $model->code, 'head' => $model->head?->name];
    }

    protected function values(Model $model): array
    {
        return ['name' => $model->name, 'code' => $model->code, 'head_user_id' => $model->head_user_id];
    }
}
