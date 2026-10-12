<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\AsignacionTurno;
use App\Models\DiaFestivo;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Rotacion;
use App\Models\Turno;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ServicioTurnos
{
    /**
     * Crea o actualiza un turno con su horario semanal (7 días) y sus pausas.
     *
     * @param  array  $datos  nombre, clave, tolerancias, dias[dia_semana, es_laboral, hora_entrada, hora_salida], pausas[]
     */
    public function guardarTurno(Empresa $empresa, ?Turno $turno, array $datos): Turno
    {
        return DB::transaction(function () use ($empresa, $turno, $datos) {
            $campos = Arr::only($datos, ['clave', 'nombre', 'tolerancia_entrada_minuto', 'tolerancia_salida_minuto', 'minimo_extra_minuto', 'activo']);

            $turno ??= new Turno(['empresa_id' => $empresa->id]);
            $turno->fill($campos)->save();

            if (isset($datos['dias'])) {
                $turno->dias()->delete();
                foreach ($datos['dias'] as $dia) {
                    $laboral = (bool) $dia['es_laboral'];
                    $turno->dias()->create([
                        'dia_semana' => $dia['dia_semana'],
                        'es_laboral' => $laboral,
                        'hora_entrada' => $laboral ? $dia['hora_entrada'] : null,
                        'hora_salida' => $laboral ? $dia['hora_salida'] : null,
                    ]);
                }
            }

            if (isset($datos['pausas'])) {
                $turno->pausas()->delete();
                foreach ($datos['pausas'] as $pausa) {
                    $turno->pausas()->create(Arr::only($pausa, ['nombre', 'hora_inicio', 'duracion_minuto', 'es_pagada', 'requiere_checada']));
                }
            }

            return $turno->load('dias', 'pausas');
        });
    }

    /**
     * @param  array  $datos  nombre, unidad, activo, pasos[] (turno_id o null = descanso)
     */
    public function guardarRotacion(Empresa $empresa, ?Rotacion $rotacion, array $datos): Rotacion
    {
        return DB::transaction(function () use ($empresa, $rotacion, $datos) {
            $rotacion ??= new Rotacion(['empresa_id' => $empresa->id]);
            $rotacion->fill(Arr::only($datos, ['nombre', 'unidad', 'activo']))->save();

            if (isset($datos['pasos'])) {
                $rotacion->pasos()->delete();
                foreach (array_values($datos['pasos']) as $posicion => $turnoId) {
                    $rotacion->pasos()->create(['posicion' => $posicion, 'turno_id' => $turnoId]);
                }
            }

            return $rotacion->load('pasos.turno');
        });
    }

    /**
     * Asigna turno fijo o rotación desde una fecha; la asignación anterior termina el día previo.
     *
     * @param  array{turno_id?: ?int, rotacion_id?: ?int, posicion_inicial?: int, fecha_inicio: string, motivo?: ?string}  $datos
     */
    public function asignar(Empleado $empleado, array $datos, Usuario $registrador): AsignacionTurno
    {
        if (! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('EMPLEADO_DE_BAJA', "{$empleado->nombreCompleto()} está dado de baja.", 422);
        }

        $inicio = $datos['fecha_inicio'];
        $vigente = $empleado->asignacionesTurno()->whereNull('fecha_fin')->latest('fecha_inicio')->first();

        if ($vigente && $inicio < $vigente->fecha_inicio->toDateString()) {
            throw new ErrorNegocio(
                'FECHA_INVALIDA',
                "{$empleado->nombreCompleto()} ya tiene un turno desde el ".$vigente->fecha_inicio->format('d/m/Y').'.',
                422,
            );
        }

        return DB::transaction(function () use ($empleado, $vigente, $datos, $inicio, $registrador) {
            $valores = [
                'turno_id' => $datos['turno_id'] ?? null,
                'rotacion_id' => $datos['rotacion_id'] ?? null,
                'posicion_inicial' => $datos['posicion_inicial'] ?? 0,
                'motivo' => $datos['motivo'] ?? null,
                'registrado_por' => $registrador->id,
            ];

            // Mismo día de inicio: es una corrección de la asignación.
            if ($vigente && $inicio === $vigente->fecha_inicio->toDateString()) {
                $vigente->update($valores);

                return $vigente;
            }

            $vigente?->update(['fecha_fin' => CarbonImmutable::parse($inicio)->subDay()->toDateString()]);

            return $empleado->asignacionesTurno()->create([...$valores, 'fecha_inicio' => $inicio]);
        });
    }

    /**
     * Asigna el mismo turno o rotación a varios empleados. Todo o nada.
     *
     * @return int empleados asignados
     */
    public function asignarMasivo(Builder $empleados, array $datos, Usuario $registrador): int
    {
        return DB::transaction(function () use ($empleados, $datos, $registrador) {
            $total = 0;

            $empleados->enAlta()->each(function (Empleado $empleado) use ($datos, $registrador, &$total) {
                $this->asignar($empleado, $datos, $registrador);
                $total++;
            });

            return $total;
        });
    }

    /**
     * Días de descanso obligatorio del artículo 74 de la Ley Federal del Trabajo para un año.
     * Agrega los que falten; no modifica los existentes.
     *
     * @return int festivos agregados
     */
    public function cargarFestivosOficiales(Empresa $empresa, int $anio): int
    {
        $lunes = fn (int $mes, int $numero) => CarbonImmutable::create($anio, $mes, 1)
            ->firstOfMonth(CarbonImmutable::MONDAY)->addWeeks($numero - 1);

        $festivos = [
            [CarbonImmutable::create($anio, 1, 1), 'Año Nuevo'],
            [$lunes(2, 1), 'Día de la Constitución'],
            [$lunes(3, 3), 'Natalicio de Benito Juárez'],
            [CarbonImmutable::create($anio, 5, 1), 'Día del Trabajo'],
            [CarbonImmutable::create($anio, 9, 16), 'Día de la Independencia'],
            [$lunes(11, 3), 'Día de la Revolución'],
            [CarbonImmutable::create($anio, 12, 25), 'Navidad'],
        ];

        // Transmisión del Poder Ejecutivo Federal: cada seis años (2024, 2030…), el 1 de octubre.
        if (($anio - 2024) % 6 === 0) {
            $festivos[] = [CarbonImmutable::create($anio, 10, 1), 'Transmisión del Poder Ejecutivo Federal'];
        }

        $agregados = 0;

        foreach ($festivos as [$fecha, $nombre]) {
            $festivo = DiaFestivo::firstOrCreate(
                ['empresa_id' => $empresa->id, 'fecha' => $fecha->toDateString()],
                ['nombre' => $nombre, 'es_obligatorio' => true],
            );

            $agregados += $festivo->wasRecentlyCreated ? 1 : 0;
        }

        return $agregados;
    }
}
