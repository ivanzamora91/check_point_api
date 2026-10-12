<?php

namespace App\Http\Resources;

use App\Models\EventoAsistencia;
use Illuminate\Http\Request;

/**
 * Checada para los paneles de administración: agrega empleado, captura, revisión y corrección.
 *
 * @mixin EventoAsistencia
 */
class EventoAsistenciaDetalleResource extends EventoAsistenciaResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            ...parent::toArray($request),
            'empleado' => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
            ],
            'creado_por' => $this->creador?->nombre,
            'revisado_por' => $this->revisor?->nombre,
            'fecha_revision' => $this->fecha_revision?->setTimezone($zona)->toIso8601String(),
            'comentario_revision' => $this->comentario_revision,
            'evento_origen_id' => $this->evento_origen_id,
        ];
    }
}
