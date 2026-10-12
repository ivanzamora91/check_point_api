<?php

namespace App\Servicios;

use App\Models\Turno;
use Carbon\CarbonImmutable;

/**
 * Lo que le toca a un empleado en un día: si trabaja, con qué turno y en qué horario.
 * Una jornada nocturna pertenece al día en que empieza aunque termine al siguiente.
 */
final readonly class JornadaProgramada
{
    public const LABORAL = 'laboral';

    public const DESCANSO = 'descanso';

    public const FESTIVO = 'festivo';

    public const SIN_TURNO = 'sin_turno';

    /**
     * @param  string  $origen  turno_fijo | rotacion | excepcion_empleado | excepcion_empresa | festivo | sin_asignacion
     * @param  list<array{nombre: string, hora_inicio: ?string, duracion_minuto: int, es_pagada: bool, requiere_checada: bool}>  $pausas
     */
    public function __construct(
        public string $fecha,
        public string $tipo,
        public string $origen,
        public ?Turno $turno = null,
        public ?CarbonImmutable $entrada = null,
        public ?CarbonImmutable $salida = null,
        public array $pausas = [],
        public ?string $detalle = null,
    ) {}

    public function esLaboral(): bool
    {
        return $this->tipo === self::LABORAL;
    }

    /** Minutos a trabajar: de la entrada a la salida, menos las pausas no pagadas. */
    public function minutosProgramados(): int
    {
        if (! $this->entrada || ! $this->salida) {
            return 0;
        }

        return (int) $this->entrada->diffInMinutes($this->salida) - $this->minutosPausaNoPagada();
    }

    /** Pausas del turno que no se pagan (descansos fijos). */
    public function minutosPausaNoPagada(): int
    {
        return array_sum(array_map(fn ($p) => $p['es_pagada'] ? 0 : $p['duracion_minuto'], $this->pausas));
    }

    public function toArray(): array
    {
        return [
            'fecha' => $this->fecha,
            'tipo' => $this->tipo,
            'origen' => $this->origen,
            'detalle' => $this->detalle,
            'turno' => $this->turno?->only(['id', 'nombre']),
            'entrada' => $this->entrada?->toIso8601String(),
            'salida' => $this->salida?->toIso8601String(),
            'cruza_medianoche' => $this->entrada && $this->salida && $this->salida->toDateString() !== $this->entrada->toDateString(),
            'minutos_programados' => $this->minutosProgramados(),
            'tolerancia_entrada_minuto' => $this->turno?->tolerancia_entrada_minuto,
            'tolerancia_salida_minuto' => $this->turno?->tolerancia_salida_minuto,
            'minimo_extra_minuto' => $this->turno?->minimo_extra_minuto,
            'pausas' => $this->pausas,
        ];
    }
}
