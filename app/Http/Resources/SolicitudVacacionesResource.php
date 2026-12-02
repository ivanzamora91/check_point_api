<?php

namespace App\Http\Resources;

use App\Models\AprobacionPermiso;
use App\Models\PermisoLaboral;
use App\Servicios\ServicioVacaciones;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Solicitud de vacaciones con sus pasos de aprobación.
 *
 * @mixin PermisoLaboral
 */
class SolicitudVacacionesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            'id' => $this->id,
            'empleado' => $this->whenLoaded('empleado', fn () => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
                'departamento' => $this->empleado->asignacionVigente?->departamento?->nombre,
            ]),
            'fecha_inicio' => $this->fecha_inicio->toDateString(),
            'fecha_fin' => $this->fecha_fin->toDateString(),
            // Las solicitudes anteriores a activar el módulo no guardan los días: se calculan con sus fechas.
            'dias' => app(ServicioVacaciones::class)->diasDe($this->resource),
            'estatus' => $this->estatus,
            'motivo' => $this->motivo,
            'comentario' => $this->comentario,
            'paso_actual' => $this->paso_actual,
            // Documento en Microsip (política "documento"): por_registrar | registrado | error | por_cancelar | cancelado.
            'estatus_microsip' => $this->estatus_microsip,
            'documento_microsip' => $this->clave_externa,
            'mensaje_microsip' => $this->mensaje_microsip,
            'pasos' => $this->whenLoaded('aprobaciones', fn () => $this->aprobaciones->map(fn (AprobacionPermiso $a) => [
                'paso' => $a->paso,
                'tipo' => $a->tipo,
                'estatus' => $a->estatus,
                'aprobador' => $a->aprobador?->nombre,
                'resuelto_por' => $a->resolutor?->nombre,
                'fecha_resolucion' => $a->fecha_resolucion?->setTimezone($zona)->toIso8601String(),
                'comentario' => $a->comentario,
            ])->values()),
            'solicitado_por' => $this->solicitante?->nombre,
            'fecha_creacion' => $this->fecha_creacion?->toImmutable()->setTimezone($zona)->toIso8601String(),
            // Lo marca el controlador (no es columna): el usuario puede aprobar o rechazar el paso actual.
            'puede_resolver' => (bool) $this->resource->getAttribute('puede_resolver'),
        ];
    }
}
