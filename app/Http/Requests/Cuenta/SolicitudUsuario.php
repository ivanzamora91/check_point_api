<?php

namespace App\Http\Requests\Cuenta;

use App\Models\Departamento;
use App\Models\Division;
use App\Models\Empresa;
use App\Models\Rol;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Usuario administrativo de la cuenta y sus accesos por empresa.
 */
class SolicitudUsuario extends FormRequest
{
    public function rules(): array
    {
        $creando = $this->isMethod('post');
        $usuario = $this->route('usuario');

        return [
            'nombre' => [$creando ? 'required' : 'sometimes', 'string', 'max:150'],
            'correo' => $creando
                ? ['required', 'email', 'max:150', Rule::unique('usuarios', 'correo')]
                : ['prohibited'],
            'activo' => ['sometimes', 'boolean'],
            'accesos' => [$creando ? 'required' : 'sometimes', 'array', 'min:1'],
            'accesos.*.empresa_id' => ['required', 'integer', 'distinct'],
            'accesos.*.rol_ids' => ['required', 'array', 'min:1'],
            'accesos.*.rol_ids.*' => ['integer'],
            'accesos.*.division_ids' => ['sometimes', 'array'],
            'accesos.*.division_ids.*' => ['integer'],
            'accesos.*.departamento_ids' => ['sometimes', 'array'],
            'accesos.*.departamento_ids.*' => ['integer'],
        ];
    }

    /** Todo lo referenciado debe pertenecer a la cuenta del administrador (y a la empresa del acceso). */
    public function after(): array
    {
        return [function (Validator $validator) {
            $cuentaId = $this->user()->cuenta_id;
            $empresas = Empresa::where('cuenta_id', $cuentaId)->pluck('id')->all();
            $roles = Rol::where(fn ($q) => $q->whereNull('cuenta_id')->orWhere('cuenta_id', $cuentaId))->pluck('id')->all();

            foreach ((array) $this->input('accesos', []) as $i => $acceso) {
                $empresaId = (int) ($acceso['empresa_id'] ?? 0);

                if (! in_array($empresaId, $empresas, true)) {
                    $validator->errors()->add("accesos.{$i}.empresa_id", 'La empresa no pertenece a su cuenta.');

                    continue;
                }

                if (array_diff((array) ($acceso['rol_ids'] ?? []), $roles)) {
                    $validator->errors()->add("accesos.{$i}.rol_ids", 'Uno de los roles no está disponible.');
                }

                foreach (['division_ids' => Division::class, 'departamento_ids' => Departamento::class] as $campo => $modelo) {
                    $ids = (array) ($acceso[$campo] ?? []);
                    if ($ids && $modelo::where('empresa_id', $empresaId)->whereIn('id', $ids)->count() !== count(array_unique($ids))) {
                        $validator->errors()->add("accesos.{$i}.{$campo}", 'El ámbito incluye áreas que no son de esa empresa.');
                    }
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'correo.prohibited' => 'El correo es el usuario de acceso y no se puede cambiar.',
            'accesos.required' => 'Asigne al menos una empresa con un rol.',
            'accesos.*.rol_ids.required' => 'Elija al menos un rol para cada empresa.',
        ];
    }
}
