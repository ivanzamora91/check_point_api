<?php

namespace App\Http\Resources;

use App\Models\Cuenta;
use App\Servicios\ServicioSuscripcion;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cuenta */
class CuentaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'razon_social' => $this->razon_social,
            'rfc' => $this->rfc,
            'correo_contacto' => $this->correo_contacto,
            'telefono' => $this->telefono,
            'estatus' => $this->estatus,
            'es_suspension_manual' => $this->es_suspension_manual,
            'fecha_suspension' => $this->fecha_suspension?->toIso8601String(),
            'motivo_suspension' => $this->motivo_suspension,
            'vigencia' => $this->whenLoaded('ultimaSuscripcion', fn () => $this->vigencia()),
            'empresas_count' => $this->whenCounted('empresas'),
            'administradores' => $this->whenLoaded('administradores', fn () => $this->administradores
                ->map(fn ($usuario) => $usuario->only(['id', 'nombre', 'correo', 'activo', 'ultimo_acceso']))),
            'suscripciones' => SuscripcionResource::collection($this->whenLoaded('suscripciones')),
            'empresas' => EmpresaResource::collection($this->whenLoaded('empresas')),
            'fecha_creacion' => $this->fecha_creacion?->toIso8601String(),
        ];
    }

    /** Hasta cuándo opera la cuenta según su última suscripción. */
    private function vigencia(): ?array
    {
        $ultima = $this->ultimaSuscripcion;

        if ($ultima === null) {
            return null;
        }

        $servicio = app(ServicioSuscripcion::class);
        $vencimiento = CarbonImmutable::parse($ultima->fecha_vencimiento->toDateString(), config('checkpoint.zona_horaria'));

        return [
            'plan' => $ultima->relationLoaded('plan') ? $ultima->plan->only(['id', 'nombre']) : null,
            'fecha_vencimiento' => $ultima->fecha_vencimiento->toDateString(),
            'fecha_limite_gracia' => $ultima->fechaLimiteGracia()->toDateString(),
            'dias_restantes' => (int) $servicio->hoy()->diffInDays($vencimiento, false),
        ];
    }
}
