<?php

namespace App\Http\Resources;

use App\Models\Suscripcion;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Suscripcion */
class SuscripcionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $hoy = app(ServicioSuscripcion::class)->hoy();

        return [
            'id' => $this->id,
            'plan' => PlanResource::make($this->whenLoaded('plan')),
            'fecha_inicio' => $this->fecha_inicio->toDateString(),
            'fecha_vencimiento' => $this->fecha_vencimiento->toDateString(),
            'dias_gracia' => $this->dias_gracia,
            'fecha_limite_gracia' => $this->fechaLimiteGracia()->toDateString(),
            'estatus' => $this->estatus,
            'periodo' => $this->periodo($hoy),
            'registrado_por' => $this->whenLoaded('registrador', fn () => $this->registrador?->only(['id', 'nombre'])),
            'nota' => $this->nota,
            'fecha_creacion' => $this->fecha_creacion?->toIso8601String(),
        ];
    }
}
