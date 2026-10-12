<?php

namespace App\Http\Requests\Empresa;

use App\Models\ExcepcionCalendario;
use Illuminate\Validation\Rule;

/**
 * Festivo o excepción de calendario, según la ruta.
 */
class SolicitudCalendario extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        if ($this->routeIs('*.festivos.store')) {
            return [
                'fecha' => ['required', 'date', Rule::unique('dias_festivos')->where('empresa_id', $this->empresa()->id)],
                'nombre' => ['required', 'string', 'max:100'],
                'es_obligatorio' => ['sometimes', 'boolean'],
            ];
        }

        return [
            'fecha' => ['required', 'date'],
            'tipo' => ['required', Rule::in([ExcepcionCalendario::DESCANSO, ExcepcionCalendario::LABORAL, ExcepcionCalendario::CAMBIO_TURNO])],
            'turno_id' => ['required_if:tipo,'.ExcepcionCalendario::CAMBIO_TURNO, 'nullable', 'integer', $this->existeEnEmpresa('turnos')],
            'empleado_id' => ['nullable', 'integer', $this->existeEnEmpresa('empleados')],
            'motivo' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['fecha.unique' => 'Ya hay un festivo registrado en esa fecha.'];
    }
}
