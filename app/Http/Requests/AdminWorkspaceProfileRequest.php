<?php

namespace App\Http\Requests;

use App\Services\HospedaAdminAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminWorkspaceProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80', Rule::unique('hospeda_admin_profiles')->ignore($this->route('profile'))],
            'permissions' => ['required', 'array', 'min:1', 'max:10'],
            'permissions.*' => ['required', 'distinct', Rule::in(array_keys(HospedaAdminAccess::ASSIGNABLE))],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function after(): array
    {
        return [function ($validator): void {
            $permissions = $this->input('permissions');
            if (! is_array($permissions)) {
                return;
            }
            foreach (['conteudo' => 'propriedades', 'moderacao' => 'avaliacoes'] as $action => $module) {
                if (in_array($action, $permissions, true) && ! in_array($module, $permissions, true)) {
                    $validator->errors()->add('permissions', 'Inclua a permissão de consulta do módulo antes de autorizar alterações.');
                }
            }
        }];
    }
}
