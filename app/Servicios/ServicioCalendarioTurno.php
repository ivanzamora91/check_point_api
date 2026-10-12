<?php

namespace App\Servicios;

use App\Models\AsignacionTurno;
use App\Models\DiaFestivo;
use App\Models\Empleado;
use App\Models\ExcepcionCalendario;
use App\Models\Rotacion;
use App\Models\Turno;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Support\Collection;

/**
 * Qué le toca a un empleado cada día. Prioridad: excepción del empleado > excepción de la empresa
 * > festivo obligatorio > turno fijo o paso de la rotación vigente.
 */
class ServicioCalendarioTurno
{
    public function jornada(Empleado $empleado, string $fecha): JornadaProgramada
    {
        return $this->calendario($empleado, $fecha, $fecha)[0];
    }

    /**
     * @return list<JornadaProgramada>
     */
    public function calendario(Empleado $empleado, string $desde, string $hasta): array
    {
        $empresa = $empleado->empresa;

        $asignaciones = $empleado->asignacionesTurno()
            ->whereDate('fecha_inicio', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $desde))
            ->with(['turno.dias', 'turno.pausas', 'rotacion.pasos.turno.dias', 'rotacion.pasos.turno.pausas'])
            ->get();

        $festivos = DiaFestivo::where('empresa_id', $empresa->id)
            ->whereBetween('fecha', [$desde, $hasta])
            ->get()
            ->keyBy(fn ($f) => $f->fecha->toDateString());

        $excepciones = ExcepcionCalendario::where('empresa_id', $empresa->id)
            ->where(fn ($q) => $q->whereNull('empleado_id')->orWhere('empleado_id', $empleado->id))
            ->whereBetween('fecha', [$desde, $hasta])
            ->with('turno.dias', 'turno.pausas')
            ->get();

        $jornadas = [];

        foreach (CarbonPeriodImmutable::create($desde, $hasta) as $dia) {
            $fecha = $dia->toDateString();
            $delDia = $excepciones->filter(fn ($e) => $e->fecha->toDateString() === $fecha);

            $jornadas[] = $this->resolverDia(
                $fecha,
                $empresa->zona_horaria,
                $asignaciones->first(fn ($a) => $a->fecha_inicio->toDateString() <= $fecha
                    && ($a->fecha_fin === null || $a->fecha_fin->toDateString() >= $fecha)),
                $festivos->get($fecha),
                // La del empleado gana sobre la de toda la empresa.
                $delDia->first(fn ($e) => $e->empleado_id !== null) ?? $delDia->first(),
            );
        }

        return $jornadas;
    }

    private function resolverDia(
        string $fecha,
        string $zona,
        ?AsignacionTurno $asignacion,
        ?DiaFestivo $festivo,
        ?ExcepcionCalendario $excepcion,
    ): JornadaProgramada {
        [$turnoBase, $origenBase, $detalleBase] = $this->turnoDelDia($asignacion, $fecha);

        if ($excepcion) {
            $origen = $excepcion->empleado_id ? 'excepcion_empleado' : 'excepcion_empresa';

            if ($excepcion->tipo === ExcepcionCalendario::DESCANSO) {
                return new JornadaProgramada($fecha, JornadaProgramada::DESCANSO, $origen, detalle: $excepcion->motivo);
            }

            // laboral o cambio de turno: el turno indicado o, si no, el que le tocaba.
            $turno = $excepcion->turno ?? $turnoBase;

            if ($turno) {
                return $this->laboral($fecha, $zona, $turno, $origen, $excepcion->motivo, forzarLaboral: true);
            }
        }

        if ($festivo?->es_obligatorio && $turnoBase && $turnoBase->dia($this->diaSemana($fecha))?->es_laboral) {
            return new JornadaProgramada($fecha, JornadaProgramada::FESTIVO, 'festivo', $turnoBase, detalle: $festivo->nombre);
        }

        if (! $turnoBase) {
            return new JornadaProgramada(
                $fecha,
                $origenBase === 'rotacion' ? JornadaProgramada::DESCANSO : JornadaProgramada::SIN_TURNO,
                $origenBase,
                detalle: $detalleBase,
            );
        }

        return $this->laboral($fecha, $zona, $turnoBase, $origenBase, $detalleBase);
    }

    /**
     * @return array{0: ?Turno, 1: string, 2: ?string} turno, origen, detalle
     */
    private function turnoDelDia(?AsignacionTurno $asignacion, string $fecha): array
    {
        if (! $asignacion) {
            return [null, 'sin_asignacion', null];
        }

        if ($asignacion->turno_id) {
            return [$asignacion->turno, 'turno_fijo', null];
        }

        $rotacion = $asignacion->rotacion;
        $pasos = $rotacion->pasos;

        if ($pasos->isEmpty()) {
            return [null, 'rotacion', null];
        }

        $inicio = CarbonImmutable::parse($asignacion->fecha_inicio->toDateString());
        $dia = CarbonImmutable::parse($fecha);

        // Por semana, los cambios ocurren cada lunes; por día, cada día.
        $transcurridos = $rotacion->unidad === Rotacion::POR_SEMANA
            ? intdiv((int) $inicio->startOfWeek()->diffInDays($dia->startOfWeek()), 7)
            : (int) $inicio->diffInDays($dia);

        $indice = ($asignacion->posicion_inicial + $transcurridos) % $pasos->count();
        $paso = $pasos[$indice];

        return [$paso->turno, 'rotacion', "{$rotacion->nombre}: paso ".($indice + 1).' de '.$pasos->count()];
    }

    private function laboral(string $fecha, string $zona, Turno $turno, string $origen, ?string $detalle, bool $forzarLaboral = false): JornadaProgramada
    {
        $horario = $turno->dia($this->diaSemana($fecha));

        // Una excepción "laboral" en un día que el turno descansa usa el primer horario laboral del turno.
        if ((! $horario || ! $horario->es_laboral) && $forzarLaboral) {
            $horario = $turno->dias->firstWhere('es_laboral', true);
        }

        if (! $horario || ! $horario->es_laboral) {
            return new JornadaProgramada($fecha, JornadaProgramada::DESCANSO, $origen, $turno, detalle: $detalle);
        }

        $entrada = CarbonImmutable::parse("{$fecha} {$horario->hora_entrada}", $zona);
        $salida = CarbonImmutable::parse("{$fecha} {$horario->hora_salida}", $zona);

        if ($salida->lessThanOrEqualTo($entrada)) {
            $salida = $salida->addDay();
        }

        return new JornadaProgramada(
            $fecha,
            JornadaProgramada::LABORAL,
            $origen,
            $turno,
            $entrada,
            $salida,
            $this->pausas($turno->pausas),
            $detalle,
        );
    }

    private function pausas(Collection $pausas): array
    {
        return $pausas->map(fn ($p) => [
            'nombre' => $p->nombre,
            'hora_inicio' => $p->hora_inicio ? substr($p->hora_inicio, 0, 5) : null,
            'duracion_minuto' => $p->duracion_minuto,
            'es_pagada' => $p->es_pagada,
            'requiere_checada' => $p->requiere_checada,
        ])->values()->all();
    }

    private function diaSemana(string $fecha): int
    {
        return CarbonImmutable::parse($fecha)->dayOfWeekIso;
    }
}
