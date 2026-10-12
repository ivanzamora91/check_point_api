<?php

namespace App\Http\Resources;

use App\Models\PermisoLaboral;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PermisoLaboral */
class PermisoLaboralResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            'id' => $this->id,
            'tipo' => $this->tipo->only(['id', 'clave', 'nombre', 'es_con_goce']),
            'fecha_inicio' => $this->fecha_inicio->toDateString(),
            'fecha_fin' => $this->fecha_fin->toDateString(),
            'dias' => $this->dias(),
            'estatus' => $this->estatus,
            'motivo' => $this->motivo,
            'empleado' => $this->whenLoaded('empleado', fn () => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
            ]),
            'solicitado_por' => $this->solicitante?->nombre,
            'autorizado_por' => $this->autorizador?->nombre,
            'fecha_autorizacion' => $this->fecha_autorizacion?->setTimezone($zona)->toIso8601String(),
            'comentario' => $this->comentario,
            'fecha_creacion' => $this->fecha_creacion?->toImmutable()->setTimezone($zona)->toIso8601String(),
        ];
    }
}
