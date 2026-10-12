<?php

namespace App\Http\Requests\Sistema;

use Illuminate\Foundation\Http\FormRequest;

class SolicitudPlan extends FormRequest
{
    public function rules(): array
    {
        $requerido = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'nombre' => [$requerido, 'string', 'max:100'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'limite_empresa' => [$requerido, 'integer', 'min:1', 'max:1000'],
            'limite_empleado' => [$requerido, 'integer', 'min:1', 'max:1000000'],
            'incluye_facial' => ['sometimes', 'boolean'],
            'incluye_kiosco' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'limite_empresa' => 'límite de empresas',
            'limite_empleado' => 'límite de empleados',
        ];
    }
}
