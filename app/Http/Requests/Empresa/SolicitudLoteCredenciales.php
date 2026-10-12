<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Validation\Rule;

class SolicitudLoteCredenciales extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        return [
            // sin_credencial: sólo a quien no tiene; todos: regenera a todos los empleados en alta.
            'alcance' => ['required', Rule::in(['sin_credencial', 'todos', 'departamento', 'empleados'])],
            'departamento_id' => ['required_if:alcance,departamento', 'nullable', 'integer', $this->existeEnEmpresa('departamentos')],
            'empleado_ids' => ['required_if:alcance,empleados', 'nullable', 'array', 'min:1', 'max:5000'],
            'empleado_ids.*' => ['integer', $this->existeEnEmpresa('empleados')],
            'requiere_cambio_contrasena' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['empleado_ids' => 'empleados', 'departamento_id' => 'departamento'];
    }
}
