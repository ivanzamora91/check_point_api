<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** División, departamento o puesto. */
class CatalogoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'clave' => $this->clave,
            'nombre' => $this->nombre,
            'activo' => $this->activo,
            'division_id' => $this->when(array_key_exists('division_id', $this->getAttributes()), fn () => $this->division_id),
            'division' => $this->whenLoaded('division', fn () => $this->division?->only(['id', 'nombre'])),
            'jefe_empleado_id' => $this->when(array_key_exists('jefe_empleado_id', $this->getAttributes()), fn () => $this->jefe_empleado_id),
            'jefe' => $this->whenLoaded('jefe', fn () => $this->jefe ? [
                'id' => $this->jefe->id,
                'numero_empleado' => $this->jefe->numero_empleado,
                'nombre' => $this->jefe->nombreCompleto(),
                'tiene_usuario' => (bool) $this->jefe->usuario?->activo,
            ] : null),
            // Empleados que hoy lo tienen asignado.
            'empleados' => $this->whenCounted('asignacionesVigentes'),
        ];
    }
}
