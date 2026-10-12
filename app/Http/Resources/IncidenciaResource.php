<?php

namespace App\Http\Resources;

use App\Models\Incidencia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Incidencia */
class IncidenciaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'fecha' => $this->fecha->toDateString(),
            'tipo' => $this->tipo,
            'origen' => $this->origen,
            'minuto' => $this->minuto,
            'estatus' => $this->estatus,
            'descripcion' => $this->descripcion,
            'jornada_id' => $this->jornada_id,
            'empleado' => $this->whenLoaded('empleado', fn () => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
            ]),
            'resuelto_por' => $this->resolutor?->nombre,
            'fecha_resolucion' => $this->fecha_resolucion?->setTimezone($this->empresa->zona_horaria)->toIso8601String(),
            'comentario_resolucion' => $this->comentario_resolucion,
        ];
    }
}
