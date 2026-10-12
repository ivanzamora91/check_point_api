<?php

namespace App\Http\Resources;

use App\Models\AsignacionTurno;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AsignacionTurno */
class AsignacionTurnoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'turno' => $this->turno?->only(['id', 'nombre']),
            'rotacion' => $this->rotacion?->only(['id', 'nombre', 'unidad']),
            'posicion_inicial' => $this->posicion_inicial,
            'fecha_inicio' => $this->fecha_inicio->toDateString(),
            'fecha_fin' => $this->fecha_fin?->toDateString(),
            'motivo' => $this->motivo,
        ];
    }
}
