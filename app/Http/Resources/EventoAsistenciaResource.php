<?php

namespace App\Http\Resources;

use App\Models\EventoAsistencia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Checada con sus horas en la zona horaria de la empresa (vista del propio empleado).
 *
 * @mixin EventoAsistencia
 */
class EventoAsistenciaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $zona = $this->empresa->zona_horaria;

        return [
            'id' => $this->id,
            'tipo' => $this->tipo,
            'metodo' => $this->metodo,
            'origen' => $this->origen,
            'fecha_hora' => $this->fecha_hora_evento->setTimezone($zona)->toIso8601String(),
            'fecha_hora_dispositivo' => $this->fecha_hora_dispositivo?->setTimezone($zona)->toIso8601String(),
            'fecha_hora_recepcion' => $this->fecha_hora_recepcion->setTimezone($zona)->toIso8601String(),
            'es_fuera_linea' => $this->es_fuera_linea,
            'latitud' => $this->latitud,
            'longitud' => $this->longitud,
            'precision_metro' => $this->precision_metro,
            'ubicacion' => $this->ubicacion?->only(['id', 'nombre']),
            'distancia_metro' => $this->distancia_metro,
            'es_dentro_geocerca' => $this->es_dentro_geocerca,
            'estatus' => $this->estatus,
            'codigo_motivo' => $this->codigo_motivo,
            'motivo' => $this->motivo,
            'clave_idempotencia' => $this->clave_idempotencia,
        ];
    }
}
