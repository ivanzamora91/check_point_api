<?php

namespace App\Http\Resources;

use App\Models\EjecucionCalculo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EjecucionCalculo */
class EjecucionCalculoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            'id' => $this->id,
            'fecha_desde' => $this->fecha_desde->toDateString(),
            'fecha_hasta' => $this->fecha_hasta->toDateString(),
            'alcance' => $this->alcance,
            'motivo' => $this->motivo,
            'estatus' => $this->estatus,
            'ejecutado_por' => $this->ejecutor?->nombre,
            'fecha_hora_inicio' => $this->fecha_hora_inicio->setTimezone($zona)->toIso8601String(),
            'fecha_hora_fin' => $this->fecha_hora_fin?->setTimezone($zona)->toIso8601String(),
            'jornada_calculada' => $this->jornada_calculada,
            'jornada_modificada' => $this->jornada_modificada,
            'mensaje_error' => $this->mensaje_error,
        ];
    }
}
