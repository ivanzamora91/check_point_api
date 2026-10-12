<?php

namespace App\Http\Resources;

use App\Models\LoteCredenciales;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LoteCredenciales */
class LoteCredencialesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filtro' => $this->filtro,
            'requiere_cambio_contrasena' => $this->requiere_cambio_contrasena,
            'estatus' => $this->estatus,
            'total' => $this->total,
            'disponible' => $this->disponible(),
            'fecha_expiracion' => $this->fecha_expiracion?->toIso8601String(),
            'mensaje_error' => $this->mensaje_error,
            'generado_por' => $this->whenLoaded('generador', fn () => $this->generador->nombre),
            'fecha_creacion' => $this->fecha_creacion?->toIso8601String(),
        ];
    }
}
