<?php

namespace App\Http\Resources;

use App\Models\Turno;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Turno */
class TurnoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $hora = fn (?string $valor) => $valor ? substr($valor, 0, 5) : null;

        return [
            'id' => $this->id,
            'clave' => $this->clave,
            'nombre' => $this->nombre,
            'tolerancia_entrada_minuto' => $this->tolerancia_entrada_minuto,
            'tolerancia_salida_minuto' => $this->tolerancia_salida_minuto,
            'minimo_extra_minuto' => $this->minimo_extra_minuto,
            'activo' => $this->activo,
            'dias' => $this->whenLoaded('dias', fn () => $this->dias->map(fn ($d) => [
                'dia_semana' => $d->dia_semana,
                'es_laboral' => $d->es_laboral,
                'hora_entrada' => $hora($d->hora_entrada),
                'hora_salida' => $hora($d->hora_salida),
                'cruza_medianoche' => $d->cruzaMedianoche(),
            ])),
            'pausas' => $this->whenLoaded('pausas', fn () => $this->pausas->map(fn ($p) => [
                'nombre' => $p->nombre,
                'hora_inicio' => $hora($p->hora_inicio),
                'duracion_minuto' => $p->duracion_minuto,
                'es_pagada' => $p->es_pagada,
                'requiere_checada' => $p->requiere_checada,
            ])),
            'empleados' => $this->whenCounted('asignacionesVigentes'),
        ];
    }
}
