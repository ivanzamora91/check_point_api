<?php

namespace App\Http\Resources;

use App\Models\Jornada;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jornada calculada con sus horas en la zona de la empresa.
 *
 * @mixin Jornada
 */
class JornadaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;
        $hora = fn (?CarbonImmutable $momento) => $momento?->setTimezone($zona)->toIso8601String();

        return [
            'id' => $this->id,
            'fecha' => $this->fecha->toDateString(),
            'tipo_dia' => $this->tipo_dia,
            'estatus' => $this->estatus,
            'detalle' => $this->detalle,
            'tiene_pendiente' => $this->tiene_pendiente,
            'es_vigente' => $this->es_vigente,
            'turno' => $this->turno?->only(['id', 'nombre']),
            'empleado' => $this->whenLoaded('empleado', fn () => [
                'id' => $this->empleado->id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre' => $this->empleado->nombreCompleto(),
            ]),
            'entrada_programada' => $hora($this->entrada_programada),
            'salida_programada' => $hora($this->salida_programada),
            'entrada_real' => $hora($this->entrada_real),
            'salida_real' => $hora($this->salida_real),
            'minuto_programado' => $this->minuto_programado,
            'minuto_trabajado' => $this->minuto_trabajado,
            'minuto_pausa' => $this->minuto_pausa,
            'minuto_neto' => $this->minuto_neto,
            'minuto_retardo' => $this->minuto_retardo,
            'minuto_salida_anticipada' => $this->minuto_salida_anticipada,
            'minuto_extra_calculado' => $this->minuto_extra_calculado,
            'minuto_extra_autorizado' => $this->minuto_extra_autorizado,
            'intervalos' => $this->whenLoaded('intervalos', fn () => $this->intervalos->map(fn ($i) => [
                'tipo' => $i->tipo,
                'inicio' => $hora($i->inicio),
                'fin' => $hora($i->fin),
                'minuto' => $i->minuto,
            ])),
            'incidencias' => IncidenciaResource::collection($this->whenLoaded('incidencias')),
            'calculada' => $hora(CarbonImmutable::parse($this->fecha_creacion)),
            'ejecucion' => $this->whenLoaded('ejecucion', fn () => $this->ejecucion ? [
                'id' => $this->ejecucion->id,
                'motivo' => $this->ejecucion->motivo,
                'ejecutado_por' => $this->ejecucion->ejecutor?->nombre,
            ] : null),
        ];
    }
}
