<?php

namespace App\Http\Requests\Empresa;

/**
 * Baja, reingreso o cambio de asignación, según la ruta.
 */
class SolicitudMovimientoEmpleado extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $empleadoId = $this->route('empleado')->id;

        return match (true) {
            $this->routeIs('*.baja') => [
                'fecha' => ['required', 'date'],
                'motivo' => ['required', 'string', 'max:255'],
            ],
            $this->routeIs('*.reingreso') => [
                'fecha' => ['required', 'date'],
                'motivo' => ['nullable', 'string', 'max:255'],
                ...$this->reglasAsignacion($empleadoId),
            ],
            default => [
                'fecha_inicio' => ['required', 'date'],
                'motivo' => ['nullable', 'string', 'max:255'],
                ...$this->reglasAsignacion($empleadoId),
            ],
        };
    }
}
