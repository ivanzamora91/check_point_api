<?php

namespace App\Servicios\Calculo;

use App\Models\EventoAsistencia;
use Carbon\CarbonImmutable;

/**
 * Tramo continuo de checadas de un empleado: entrada, comidas y salida. Si falta la entrada o la salida
 * la sesión queda incompleta y no suma tiempo trabajado.
 */
final class SesionTrabajo
{
    public ?EventoAsistencia $entrada = null;

    public ?EventoAsistencia $salida = null;

    /** @var list<array{0: ?EventoAsistencia, 1: ?EventoAsistencia}> salida y regreso de cada comida */
    public array $comidas = [];

    /** @param  CarbonImmutable  $ancla  hora de la primera checada de la sesión (decide a qué día pertenece) */
    public function __construct(public readonly CarbonImmutable $ancla) {}

    public function completa(): bool
    {
        return $this->entrada !== null && $this->salida !== null;
    }

    public function minutos(): int
    {
        return $this->completa() ? self::minutosEntre($this->entrada->fecha_hora_evento, $this->salida->fecha_hora_evento) : 0;
    }

    /** Minutos de las comidas con salida y regreso registrados. */
    public function minutosComida(): int
    {
        return array_sum(array_map(
            fn (array $c) => $c[0] && $c[1] ? self::minutosEntre($c[0]->fecha_hora_evento, $c[1]->fecha_hora_evento) : 0,
            $this->comidas,
        ));
    }

    public function tuvoComida(): bool
    {
        return array_filter($this->comidas, fn (array $c) => $c[0] && $c[1]) !== [];
    }

    public static function minutosEntre(CarbonImmutable $desde, CarbonImmutable $hasta): int
    {
        return max(0, intdiv($hasta->getTimestamp() - $desde->getTimestamp(), 60));
    }

    /**
     * Agrupa las checadas aceptadas (en orden) en sesiones. Una entrada con otra sesión abierta, o una checada
     * más de 18 horas después del inicio, cierra la anterior como incompleta.
     *
     * @param  iterable<EventoAsistencia>  $eventos
     * @return list<self>
     */
    public static function armar(iterable $eventos, int $horasMaximas): array
    {
        $sesiones = [];
        $actual = null;

        foreach ($eventos as $evento) {
            $momento = $evento->fecha_hora_evento;

            if ($actual && $momento->greaterThan($actual->ancla->addHours($horasMaximas))) {
                $sesiones[] = $actual;
                $actual = null;
            }

            switch ($evento->tipo) {
                case EventoAsistencia::ENTRADA:
                    if ($actual) {
                        $sesiones[] = $actual;
                    }
                    $actual = new self($momento);
                    $actual->entrada = $evento;
                    break;

                case EventoAsistencia::SALIDA_COMIDA:
                    $actual ??= new self($momento);
                    $actual->comidas[] = [$evento, null];
                    break;

                case EventoAsistencia::REGRESO_COMIDA:
                    $actual ??= new self($momento);
                    $ultima = array_key_last($actual->comidas);
                    if ($ultima !== null && $actual->comidas[$ultima][1] === null) {
                        $actual->comidas[$ultima][1] = $evento;
                    } else {
                        $actual->comidas[] = [null, $evento];
                    }
                    break;

                case EventoAsistencia::SALIDA:
                    $actual ??= new self($momento);
                    $actual->salida = $evento;
                    $sesiones[] = $actual;
                    $actual = null;
                    break;
            }
        }

        if ($actual) {
            $sesiones[] = $actual;
        }

        return $sesiones;
    }
}
