<?php

namespace App\Http\Resources;

use App\Models\Rotacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Rotacion */
class RotacionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'unidad' => $this->unidad,
            'activo' => $this->activo,
            'pasos' => $this->whenLoaded('pasos', fn () => $this->pasos->map(fn ($paso) => [
                'posicion' => $paso->posicion,
                'turno' => $paso->turno?->only(['id', 'nombre']),
            ])),
            'empleados' => $this->whenCounted('asignacionesVigentes'),
        ];
    }
}
