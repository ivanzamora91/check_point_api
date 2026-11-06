<?php

namespace App\Servicios;

use App\Models\EjecucionCalculo;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Models\Incidencia;
use App\Models\Jornada;
use App\Models\PermisoLaboral;
use App\Models\SolicitudTiempoExtra;
use App\Models\Usuario;
use App\Servicios\Calculo\SesionTrabajo;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Motor de cálculo: convierte checadas + turno + calendario + política + permisos en jornadas e incidencias.
 *
 * Reglas:
 * - Las checadas aceptadas se agrupan en sesiones (entrada → comidas → salida). Cada sesión pertenece al día
 *   cuya entrada programada está más cerca (así un turno nocturno queda en el día en que empieza).
 * - La comida la decide la política: medida si se checa (por_checada / flexible), fija (tiempo_fijo), o no se
 *   descuenta (sin_descuento). Las pausas no pagadas del turno son descansos adicionales.
 * - Sólo hay falta si el día era laboral, ya terminó, no hay permiso autorizado ni checadas en revisión.
 * - Un recálculo que da lo mismo no crea versión nueva; si cambia algo, la anterior queda como historial.
 */
class ServicioCalculoAsistencia
{
    /** Margen alrededor del horario para asignar una sesión a una jornada. */
    private const HORAS_VENTANA = 4;

    /** Tras la salida programada, tiempo para considerar el día terminado (faltas, salidas faltantes). */
    private const HORAS_CIERRE = 2;

    /** Con menos tiempo trabajado no se descuentan comida fija ni pausas del turno. */
    private const MINUTOS_JORNADA_CON_DESCANSO = 240;

    /** Con más empleados-día que esto, la corrida va a la cola. */
    public const LIMITE_SINCRONO = 400;

    public function __construct(
        private readonly ServicioCalendarioTurno $calendario,
        private readonly ResolvedorPoliticaAsistencia $resolvedor,
    ) {}

    /**
     * Registra una corrida (manual o automática). Se procesa con procesar(), al momento o en la cola.
     *
     * @param  array{empleado_ids?: list<int>, departamento_id?: int}  $alcance
     */
    public function iniciar(Empresa $empresa, string $desde, string $hasta, array $alcance = [], ?string $motivo = null, ?Usuario $usuario = null): EjecucionCalculo
    {
        $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();

        return EjecucionCalculo::create([
            'empresa_id' => $empresa->id,
            'fecha_desde' => $desde,
            'fecha_hasta' => min($hasta, $hoy),
            'alcance' => array_filter($alcance) ?: null,
            'motivo' => $motivo,
            'estatus' => EjecucionCalculo::EN_PROCESO,
            'ejecutado_por' => $usuario?->id,
            'fecha_hora_inicio' => CarbonImmutable::now('UTC'),
        ]);
    }

    public function procesar(EjecucionCalculo $ejecucion): EjecucionCalculo
    {
        $desde = $ejecucion->fecha_desde->toDateString();
        $hasta = $ejecucion->fecha_hasta->toDateString();
        $calculadas = 0;
        $modificadas = 0;

        try {
            foreach ($this->empleadosDelAlcance($ejecucion->empresa, $ejecucion->alcance ?? [], $desde, $hasta)->lazyById(100) as $empleado) {
                [$c, $m] = $this->calcularEmpleado($empleado, $desde, $hasta, $ejecucion);
                $calculadas += $c;
                $modificadas += $m;
            }

            $ejecucion->update([
                'estatus' => EjecucionCalculo::COMPLETADA,
                'fecha_hora_fin' => CarbonImmutable::now('UTC'),
                'jornada_calculada' => $calculadas,
                'jornada_modificada' => $modificadas,
            ]);
        } catch (Throwable $error) {
            $ejecucion->update([
                'estatus' => EjecucionCalculo::FALLIDA,
                'fecha_hora_fin' => CarbonImmutable::now('UTC'),
                'mensaje_error' => mb_substr($error->getMessage(), 0, 500),
            ]);

            throw $error;
        }

        return $ejecucion;
    }

    /** Empleados-día que abarcaría una corrida (para decidir si va a la cola). */
    public function tamano(Empresa $empresa, string $desde, string $hasta, array $alcance): int
    {
        $dias = (int) CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($hasta)) + 1;

        return $this->empleadosDelAlcance($empresa, $alcance, $desde, $hasta)->count() * max(1, $dias);
    }

    /** Recalcula al momento, sin registrar corrida: tras una checada, revisión, corrección o permiso. */
    public function recalcularEmpleado(Empleado $empleado, string $desde, string $hasta): void
    {
        $this->calcularEmpleado($empleado, $desde, $hasta, null);
    }

    /** Una checada afecta su día y, por los turnos nocturnos, el anterior. */
    public function recalcularPorEvento(EventoAsistencia $evento): void
    {
        $fecha = $evento->fecha_hora_evento->setTimezone($evento->empresa->zona_horaria);

        $this->recalcularEmpleado($evento->empleado, $fecha->subDay()->toDateString(), $fecha->toDateString());
    }

    private function empleadosDelAlcance(Empresa $empresa, array $alcance, string $desde, string $hasta): Builder
    {
        return $empresa->empleados()->getQuery()
            ->whereDate('fecha_alta', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('fecha_baja')->orWhereDate('fecha_baja', '>=', $desde))
            ->when($alcance['empleado_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($alcance['departamento_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)));
    }

    /**
     * @return array{0: int, 1: int} jornadas calculadas y modificadas
     */
    private function calcularEmpleado(Empleado $empleado, string $desde, string $hasta, ?EjecucionCalculo $ejecucion): array
    {
        $empresa = $empleado->empresa;
        $zona = $empresa->zona_horaria;
        $ahora = CarbonImmutable::now('UTC');

        // Sólo los días en que estuvo dado de alta y que ya empezaron.
        $inicio = max($desde, $empleado->fecha_alta->toDateString());
        $fin = min($hasta, $empleado->fecha_baja?->toDateString() ?? $hasta, $ahora->setTimezone($zona)->toDateString());

        if ($inicio > $fin) {
            return [0, 0];
        }

        $antes = CarbonImmutable::parse($inicio)->subDay()->toDateString();
        $despues = CarbonImmutable::parse($fin)->addDay()->toDateString();

        $programadas = collect($this->calendario->calendario($empleado, $antes, $despues))->keyBy('fecha');

        $eventos = $empleado->eventosAsistencia()
            ->validos()
            ->whereBetween('fecha_hora_evento', [
                CarbonImmutable::parse($antes, $zona)->subHours(self::HORAS_VENTANA)->utc(),
                CarbonImmutable::parse($despues, $zona)->endOfDay()->addHours(self::HORAS_VENTANA)->utc(),
            ])
            ->orderBy('fecha_hora_evento')
            ->orderBy('id')
            ->get();

        $sesiones = collect(SesionTrabajo::armar(
            $eventos->where('estatus', EventoAsistencia::ACEPTADO),
            ServicioEventoAsistencia::HORAS_JORNADA,
        ))->groupBy(fn (SesionTrabajo $s) => $this->fechaDe($s->ancla, $programadas, $zona));

        $pendientes = $eventos->where('estatus', EventoAsistencia::PENDIENTE)
            ->groupBy(fn (EventoAsistencia $e) => $this->fechaDe($e->fecha_hora_evento, $programadas, $zona));

        $permisos = $empleado->permisosLaborales()
            ->where('estatus', PermisoLaboral::AUTORIZADO)
            ->enRango($inicio, $fin)
            ->with('tipo')
            ->get();

        // Lo ya autorizado de tiempo extra pasa a cada versión nueva del día.
        $autorizados = SolicitudTiempoExtra::where('empleado_id', $empleado->id)
            ->whereIn('estatus', SolicitudTiempoExtra::AUTORIZADAS)
            ->whereBetween('fecha', [$inicio, $fin])
            ->pluck('minuto_aprobado', 'fecha')
            ->mapWithKeys(fn ($minutos, $fecha) => [substr((string) $fecha, 0, 10) => (int) $minutos]);

        $vigentes = $empleado->jornadas()->vigentes()
            ->whereBetween('fecha', [$inicio, $fin])
            ->get()
            ->keyBy(fn (Jornada $j) => $j->fecha->toDateString());

        $calculadas = 0;
        $modificadas = 0;

        foreach (CarbonPeriodImmutable::create($inicio, $fin) as $dia) {
            $fecha = $dia->toDateString();
            $permiso = $permisos->first(fn (PermisoLaboral $p) => $p->fecha_inicio->toDateString() <= $fecha && $p->fecha_fin->toDateString() >= $fecha);

            $resultado = $this->calcularDia(
                $empleado,
                $fecha,
                $programadas[$fecha],
                ($sesiones[$fecha] ?? collect())->sortBy(fn (SesionTrabajo $s) => $s->ancla->getTimestamp())->values()->all(),
                ($pendientes[$fecha] ?? collect())->count(),
                $permiso,
                $ahora,
            );

            $calculadas++;
            $modificadas += $this->guardar($empleado, $fecha, $resultado, $vigentes[$fecha] ?? null, $ejecucion, $autorizados[$fecha] ?? null) ? 1 : 0;
        }

        return [$calculadas, $modificadas];
    }

    /** Día al que pertenece una checada o sesión: el de la entrada programada más cercana, o su fecha local. */
    private function fechaDe(CarbonImmutable $momento, Collection $programadas, string $zona): string
    {
        $local = $momento->setTimezone($zona);
        $mejor = null;
        $distancia = PHP_INT_MAX;

        foreach ([$local->subDay(), $local, $local->addDay()] as $candidato) {
            /** @var JornadaProgramada|null $programada */
            $programada = $programadas->get($candidato->toDateString());

            if (! $programada?->esLaboral()) {
                continue;
            }

            $ventana = [$programada->entrada->subHours(self::HORAS_VENTANA), $programada->salida->addHours(self::HORAS_VENTANA)];

            if ($momento->betweenIncluded(...$ventana)) {
                $minutos = abs($momento->getTimestamp() - $programada->entrada->getTimestamp());
                if ($minutos < $distancia) {
                    [$mejor, $distancia] = [$candidato->toDateString(), $minutos];
                }
            }
        }

        return $mejor ?? $local->toDateString();
    }

    /**
     * @param  list<SesionTrabajo>  $sesiones
     * @return array{datos: array, intervalos: list<array>, incidencias: array<string, array{minuto: ?int, descripcion: string}>}
     */
    private function calcularDia(
        Empleado $empleado,
        string $fecha,
        JornadaProgramada $programada,
        array $sesiones,
        int $pendientes,
        ?PermisoLaboral $permiso,
        CarbonImmutable $ahora,
    ): array {
        $zona = $empleado->empresa->zona_horaria;
        $reglas = $this->resolvedor->resolver($empleado, $fecha)->reglas;
        $laboral = $programada->esLaboral();
        $turno = $programada->turno;

        $modalidad = $reglas['modalidad_comida'];
        $comidaPagada = (bool) $reglas['es_comida_pagada'];
        $duracionComida = (int) $reglas['duracion_comida_minuto'];

        // Lo programado ya descuenta la comida que se espera que tome.
        $comidaEsperada = ! $comidaPagada && in_array($modalidad, ['tiempo_fijo', 'por_checada'], true) ? $duracionComida : 0;
        $minutoProgramado = $laboral ? max(0, $programada->minutosProgramados() - $comidaEsperada) : 0;

        $finDelDia = $laboral ? $programada->salida : CarbonImmutable::parse($fecha, $zona)->endOfDay();
        $terminado = $ahora->greaterThanOrEqualTo($finDelDia->addHours(self::HORAS_CIERRE));

        $trabajado = array_sum(array_map(fn (SesionTrabajo $s) => $s->minutos(), $sesiones));
        $comidaMedida = array_sum(array_map(fn (SesionTrabajo $s) => $s->completa() ? $s->minutosComida() : 0, $sesiones));
        $huboComida = array_filter($sesiones, fn (SesionTrabajo $s) => $s->completa() && $s->tuvoComida()) !== [];
        $conDescanso = $trabajado >= self::MINUTOS_JORNADA_CON_DESCANSO;

        $descuentoComida = match (true) {
            $comidaPagada, $trabajado === 0 => 0,
            in_array($modalidad, ['por_checada', 'flexible'], true) && $huboComida => $comidaMedida,
            in_array($modalidad, ['tiempo_fijo', 'por_checada'], true) && $conDescanso => $duracionComida,
            default => 0,
        };
        $minutoPausa = $descuentoComida + ($conDescanso ? $programada->minutosPausaNoPagada() : 0);
        $neto = max(0, $trabajado - $minutoPausa);

        $conEntrada = array_values(array_filter($sesiones, fn (SesionTrabajo $s) => $s->entrada !== null));
        $conSalida = array_values(array_filter($sesiones, fn (SesionTrabajo $s) => $s->salida !== null));
        $entradaReal = $conEntrada[0]->entrada->fecha_hora_evento ?? null;
        $salidaReal = $conSalida ? end($conSalida)->salida->fecha_hora_evento : null;

        $incidencias = [];
        $retardo = 0;
        $anticipada = 0;
        $extra = 0;
        $hora = fn (CarbonImmutable $momento) => $momento->setTimezone($zona)->format('H:i');
        $agregar = function (string $tipo, ?int $minuto, string $descripcion) use (&$incidencias) {
            // Si se repite el tipo en el día (dos sesiones incompletas) se juntan.
            $incidencias[$tipo] = isset($incidencias[$tipo])
                ? ['minuto' => $minuto, 'descripcion' => $incidencias[$tipo]['descripcion'].' '.$descripcion]
                : ['minuto' => $minuto, 'descripcion' => $descripcion];
        };

        if ($permiso) {
            $estatus = Jornada::PERMISO;
        } elseif ($laboral) {
            if ($sesiones === []) {
                $estatus = match (true) {
                    $pendientes > 0 => Jornada::EN_REVISION,
                    ! $terminado => Jornada::EN_CURSO,
                    default => Jornada::AUSENCIA,
                };
                if ($estatus === Jornada::AUSENCIA) {
                    $agregar(Incidencia::FALTA, $minutoProgramado, 'No registró asistencia en un día laboral.');
                }
            } else {
                $toleranciaEntrada = $turno?->tolerancia_entrada_minuto ?? 0;
                $toleranciaSalida = $turno?->tolerancia_salida_minuto ?? 0;

                if ($entradaReal) {
                    $tarde = intdiv($entradaReal->getTimestamp() - $programada->entrada->getTimestamp(), 60);
                    if ($tarde > $toleranciaEntrada) {
                        $retardo = $tarde;
                        $agregar(Incidencia::RETARDO, $tarde, "Entró a las {$hora($entradaReal)}, {$tarde} min después de las {$hora($programada->entrada)}.");
                    }
                }

                if ($salidaReal) {
                    $antes = intdiv($programada->salida->getTimestamp() - $salidaReal->getTimestamp(), 60);
                    if ($antes > $toleranciaSalida) {
                        $anticipada = $antes;
                        $agregar(Incidencia::SALIDA_ANTICIPADA, $antes, "Salió a las {$hora($salidaReal)}, {$antes} min antes de las {$hora($programada->salida)}.");
                    }
                }

                $abierta = false;
                foreach ($sesiones as $sesion) {
                    if ($sesion->completa()) {
                        continue;
                    }
                    if (! $sesion->entrada) {
                        $agregar(Incidencia::CHECADA_FALTANTE, null, "Falta la entrada (hay checadas desde las {$hora($sesion->ancla)}).");
                    } elseif ($terminado) {
                        $agregar(Incidencia::CHECADA_FALTANTE, null, "Falta la salida (entró a las {$hora($sesion->entrada->fecha_hora_evento)}).");
                    } else {
                        $abierta = true;
                    }
                }

                $tolerancia = (int) $reglas['tolerancia_comida_minuto'];
                if ($huboComida && $comidaMedida > $duracionComida + $tolerancia) {
                    $exceso = $comidaMedida - $duracionComida;
                    $agregar(Incidencia::COMIDA_EXCEDIDA, $exceso, "Comió {$comidaMedida} min; se permiten {$duracionComida}.");
                }

                if ($modalidad === 'por_checada' && ! $huboComida && $conDescanso) {
                    $agregar(Incidencia::COMIDA_NO_REGISTRADA, null, "No registró su comida; se descontaron {$duracionComida} min.");
                }

                $diferencia = $neto - $minutoProgramado;
                $extra = $diferencia >= ($turno?->minimo_extra_minuto ?? 0) && $diferencia > 0 ? $diferencia : 0;

                $completas = array_filter($sesiones, fn (SesionTrabajo $s) => $s->completa()) === $sesiones;
                $estatus = match (true) {
                    $completas => Jornada::COMPLETA,
                    $abierta => Jornada::EN_CURSO,
                    default => Jornada::INCOMPLETA,
                };
            }
        } elseif ($programada->tipo === JornadaProgramada::SIN_TURNO) {
            $estatus = Jornada::SIN_TURNO;
        } else {
            $festivo = $programada->tipo === JornadaProgramada::FESTIVO;
            $estatus = $festivo ? Jornada::FESTIVO : Jornada::DESCANSO;

            if ($neto > 0) {
                $extra = $neto;
                $agregar(
                    $festivo ? Incidencia::TRABAJO_EN_FESTIVO : Incidencia::TRABAJO_EN_DESCANSO,
                    $neto,
                    sprintf('Trabajó %d:%02d h en su %s.', intdiv($neto, 60), $neto % 60, $festivo ? 'día festivo' : 'día de descanso'),
                );
            }
        }

        $datos = [
            'tipo_dia' => $programada->tipo,
            'turno_id' => $turno?->id,
            'permiso_laboral_id' => $permiso?->id,
            'entrada_programada' => $laboral ? $programada->entrada->utc() : null,
            'salida_programada' => $laboral ? $programada->salida->utc() : null,
            'entrada_real' => $entradaReal,
            'salida_real' => $salidaReal,
            'minuto_programado' => $minutoProgramado,
            'minuto_trabajado' => $trabajado,
            'minuto_pausa' => $minutoPausa,
            'minuto_neto' => $neto,
            'minuto_retardo' => $retardo,
            'minuto_salida_anticipada' => $anticipada,
            'minuto_extra_calculado' => $extra,
            'estatus' => $estatus,
            'tiene_pendiente' => $pendientes > 0,
            'detalle' => $permiso ? $permiso->tipo->nombre : $programada->detalle,
        ];

        return [
            'datos' => $datos,
            'intervalos' => $this->intervalos($sesiones),
            'incidencias' => $permiso ? [] : $incidencias,
        ];
    }

    /** @param  list<SesionTrabajo>  $sesiones */
    private function intervalos(array $sesiones): array
    {
        $intervalos = [];

        foreach ($sesiones as $sesion) {
            $intervalos[] = [
                'tipo' => 'trabajo',
                'inicio' => $sesion->entrada?->fecha_hora_evento,
                'fin' => $sesion->salida?->fecha_hora_evento,
                'minuto' => $sesion->minutos(),
                'evento_inicio_id' => $sesion->entrada?->id,
                'evento_fin_id' => $sesion->salida?->id,
            ];

            foreach ($sesion->comidas as [$salida, $regreso]) {
                $intervalos[] = [
                    'tipo' => 'comida',
                    'inicio' => $salida?->fecha_hora_evento,
                    'fin' => $regreso?->fecha_hora_evento,
                    'minuto' => $salida && $regreso ? SesionTrabajo::minutosEntre($salida->fecha_hora_evento, $regreso->fecha_hora_evento) : 0,
                    'evento_inicio_id' => $salida?->id,
                    'evento_fin_id' => $regreso?->id,
                ];
            }
        }

        return $intervalos;
    }

    /** Guarda la jornada si cambió. Devuelve true si creó una versión nueva. */
    private function guardar(Empleado $empleado, string $fecha, array $resultado, ?Jornada $vigente, ?EjecucionCalculo $ejecucion, ?int $autorizado): bool
    {
        $huella = sha1(json_encode([
            array_map(fn ($v) => $v instanceof CarbonImmutable ? $v->utc()->toIso8601String() : $v, $resultado['datos']),
            array_map(fn ($i) => [...$i, 'inicio' => $i['inicio']?->toIso8601String(), 'fin' => $i['fin']?->toIso8601String()], $resultado['intervalos']),
            $resultado['incidencias'],
        ]));

        if ($vigente?->huella === $huella) {
            return false;
        }

        DB::transaction(function () use ($empleado, $fecha, $resultado, $vigente, $ejecucion, $huella, $autorizado) {
            $vigente?->update(['es_vigente' => false]);

            $jornada = Jornada::create([
                ...$resultado['datos'],
                'empresa_id' => $empleado->empresa_id,
                'empleado_id' => $empleado->id,
                'fecha' => $fecha,
                'es_vigente' => true,
                'ejecucion_calculo_id' => $ejecucion?->id,
                'huella' => $huella,
                // Si el nuevo cálculo da menos extra que lo autorizado, se autoriza sólo lo calculado.
                'minuto_extra_autorizado' => $autorizado === null ? null : min($autorizado, $resultado['datos']['minuto_extra_calculado']),
            ]);

            $jornada->intervalos()->createMany($resultado['intervalos']);

            $this->sincronizarIncidencias($empleado, $fecha, $jornada, $resultado['incidencias']);
        });

        return true;
    }

    /**
     * Las incidencias del motor se actualizan por tipo y conservan lo que decidió una persona.
     * Las que ya no aplican y nadie atendió se descartan; las atendidas se dejan como están.
     *
     * @param  array<string, array{minuto: ?int, descripcion: string}>  $nuevas
     */
    private function sincronizarIncidencias(Empleado $empleado, string $fecha, Jornada $jornada, array $nuevas): void
    {
        $existentes = Incidencia::where('empleado_id', $empleado->id)
            ->whereDate('fecha', $fecha)
            ->where('origen', Incidencia::MOTOR)
            ->get()
            ->keyBy('tipo');

        foreach ($nuevas as $tipo => $datos) {
            $incidencia = $existentes->get($tipo);

            if (! $incidencia) {
                Incidencia::create([
                    'empresa_id' => $empleado->empresa_id,
                    'empleado_id' => $empleado->id,
                    'jornada_id' => $jornada->id,
                    'fecha' => $fecha,
                    'tipo' => $tipo,
                    'origen' => Incidencia::MOTOR,
                    'minuto' => $datos['minuto'],
                    'estatus' => Incidencia::ABIERTA,
                    'descripcion' => mb_substr($datos['descripcion'], 0, 255),
                ]);

                continue;
            }

            $cambios = ['jornada_id' => $jornada->id, 'minuto' => $datos['minuto'], 'descripcion' => mb_substr($datos['descripcion'], 0, 255)];

            // Vuelve a aplicar algo que el motor había descartado: se reabre.
            if ($incidencia->estatus === Incidencia::DESCARTADA && $incidencia->resuelto_por === null) {
                $cambios += ['estatus' => Incidencia::ABIERTA, 'fecha_resolucion' => null, 'comentario_resolucion' => null];
            }

            $incidencia->update($cambios);
        }

        // toBase(): en una colección de Eloquent, except() filtra por id del modelo, no por la llave (el tipo).
        $existentes->toBase()->except(array_keys($nuevas))
            ->where('estatus', Incidencia::ABIERTA)
            ->each(fn (Incidencia $i) => $i->update([
                'estatus' => Incidencia::DESCARTADA,
                'fecha_resolucion' => CarbonImmutable::now('UTC'),
                'comentario_resolucion' => 'Ya no aplica tras recalcular la jornada.',
            ]));
    }
}
