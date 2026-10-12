<?php

namespace App\Http\Resources;

use App\Models\AsignacionLaboral;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AsignacionLaboral */
class AsignacionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $referencia = fn (string $relacion) => $this->whenLoaded($relacion, fn () => $this->{$relacion}?->only(['id', 'nombre']));

        return [
            'id' => $this->id,
            'division' => $referencia('division'),
            'departamento' => $referencia('departamento'),
            'puesto' => $referencia('puesto'),
            'jefe' => $this->whenLoaded('jefe', fn () => $this->jefe ? [
                'id' => $this->jefe->id,
                'numero_empleado' => $this->jefe->numero_empleado,
                'nombre' => $this->jefe->nombreCompleto(),
            ] : null),
            'fecha_inicio' => $this->fecha_inicio->toDateString(),
            'fecha_fin' => $this->fecha_fin?->toDateString(),
            'motivo' => $this->motivo,
        ];
    }
}
