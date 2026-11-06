<?php

namespace App\Http\Resources;

use App\Models\SolicitudTiempoExtra;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SolicitudTiempoExtra */
class SolicitudTiempoExtraResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            'id' => $this->id,
            'fecha' => $this->fecha->toDateString(),
            'jornada_id' => $this->jornada_id,
            'empleado' => $this->whenLoaded('empleado', fn () => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
            ]),
            'jornada' => $this->whenLoaded('jornada', fn () => [
                'entrada_programada' => $this->jornada->entrada_programada?->setTimezone($zona)->toIso8601String(),
                'salida_programada' => $this->jornada->salida_programada?->setTimezone($zona)->toIso8601String(),
                'entrada_real' => $this->jornada->entrada_real?->setTimezone($zona)->toIso8601String(),
                'salida_real' => $this->jornada->salida_real?->setTimezone($zona)->toIso8601String(),
                'minuto_neto' => $this->jornada->minuto_neto,
            ]),
            'minuto_calculado' => $this->minuto_calculado,
            'minuto_solicitado' => $this->minuto_solicitado,
            'minuto_aprobado' => $this->minuto_aprobado,
            'motivo' => $this->motivo,
            'es_directa' => $this->esDirecta(),
            'estatus' => $this->estatus,
            'solicitado_por' => $this->solicitante?->nombre,
            'revisado_por' => $this->revisor?->nombre,
            'fecha_revision' => $this->fecha_revision?->setTimezone($zona)->toIso8601String(),
            'comentario' => $this->comentario,
            'fecha_creacion' => $this->fecha_creacion?->toImmutable()->setTimezone($zona)->toIso8601String(),
        ];
    }
}
