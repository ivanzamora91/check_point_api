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
            // Empleados que hoy lo tienen asignado.
            'empleados' => $this->whenCounted('asignacionesVigentes'),
        ];
    }
}
