<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Validation\Validator;

/**
 * Turno fijo o rotación para un empleado o, en la ruta masiva, para varios.
 */
class SolicitudAsignacionTurno extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $masiva = $this->routeIs('*.asignaciones-turno.masiva');

        return [
            'turno_id' => ['required_without:rotacion_id', 'nullable', 'integer', $this->existeEnEmpresa('turnos')],
            'rotacion_id' => ['required_without:turno_id', 'nullable', 'integer', $this->existeEnEmpresa('rotaciones')],
            'posicion_inicial' => ['sometimes', 'integer', 'min:0', 'max:59'],
            'fecha_inicio' => ['required', 'date'],
            'motivo' => ['nullable', 'string', 'max:255'],

            'empleado_ids' => $masiva ? ['required_without:departamento_id', 'nullable', 'array', 'min:1'] : ['prohibited'],
            'empleado_ids.*' => ['integer', $this->existeEnEmpresa('empleados')],
            'departamento_id' => $masiva ? ['nullable', 'integer', $this->existeEnEmpresa('departamentos')] : ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->filled('turno_id') && $this->filled('rotacion_id')) {
                $validator->errors()->add('turno_id', 'Elija un turno fijo o una rotación, no ambos.');
            }
        }];
    }

    public function attributes(): array
    {
        return [
            'turno_id' => 'turno',
            'rotacion_id' => 'rotación',
            'fecha_inicio' => 'fecha de inicio',
            'empleado_ids' => 'empleados',
            'posicion_inicial' => 'paso inicial',
        ];
    }
}
