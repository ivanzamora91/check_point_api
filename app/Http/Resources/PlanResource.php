<?php

namespace App\Http\Resources;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Plan */
class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'descripcion' => $this->descripcion,
            'limite_empresa' => $this->limite_empresa,
            'limite_empleado' => $this->limite_empleado,
            'incluye_facial' => $this->incluye_facial,
            'incluye_kiosco' => $this->incluye_kiosco,
            'activo' => $this->activo,
        ];
    }
}
