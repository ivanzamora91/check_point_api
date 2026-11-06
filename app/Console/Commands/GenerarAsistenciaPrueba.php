<?php

namespace App\Console\Commands;

use App\Enums\TipoUsuario;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use App\Models\Turno;
use App\Models\Usuario;
use App\Servicios\ServicioCalculoAsistencia;
use App\Servicios\ServicioEventoAsistencia;
use App\Servicios\ServicioPermisosLaborales;
use App\Servicios\ServicioTiempoExtra;
use App\Servicios\ServicioTurnos;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sólo desarrollo: genera asistencia variada para probar la prenómina y la exportación a Microsip.
 *
 * A los empleados en alta (por omisión sólo los importados de Microsip) les asigna el turno si no tienen,
 * registra checadas como recursos humanos (normales, retardos, salidas anticipadas, horas extra y faltas),
 * vacaciones, permisos sin goce e incapacidades, calcula el periodo y autoriza parte del extra.
 * El resultado es el mismo cada vez para el mismo empleado y día (no es aleatorio). Omite a quien ya tiene
 * checadas en el periodo, así que se puede volver a correr.
 */
class GenerarAsistenciaPrueba extends Command
{
    protected $signature = 'pruebas:asistencia
        {desde : Primer día (AAAA-MM-DD)}
        {hasta : Último día (AAAA-MM-DD); no puede ser futuro}
        {--empresa=1 : Id de la empresa}
        {--turno= : Turno a asignar a quien no tenga (por omisión el primero de la empresa)}
        {--todos : Incluye empleados sin clave de Microsip}';

    protected $description = 'Sólo desarrollo: genera checadas, permisos y extra de prueba en un periodo';

    private const MOTIVO = 'Prueba generada (pruebas:asistencia)';

    public function handle(
        ServicioEventoAsistencia $eventos,
        ServicioPermisosLaborales $permisos,
        ServicioTiempoExtra $extra,
        ServicioTurnos $turnos,
        ServicioCalculoAsistencia $calculo,
    ): int {
        if (app()->isProduction()) {
            $this->error('Este comando sólo se usa en desarrollo.');

            return self::FAILURE;
        }

        $empresa = Empresa::findOrFail($this->option('empresa'));
        $zona = $empresa->zona_horaria;
        $desde = CarbonImmutable::parse($this->argument('desde'), $zona)->startOfDay();
        $hasta = CarbonImmutable::parse($this->argument('hasta'), $zona)->startOfDay();
        if ($hasta->isAfter(CarbonImmutable::now($zona)->subDay()->endOfDay()) || $hasta->lt($desde)) {
            $this->error('El periodo debe terminar a más tardar ayer y "hasta" no puede ser anterior a "desde".');

            return self::FAILURE;
        }

        $rh = Usuario::where('cuenta_id', $empresa->cuenta_id)->where('tipo', TipoUsuario::Cuenta)->firstOrFail();
        $turno = $this->option('turno') ? Turno::where('empresa_id', $empresa->id)->findOrFail($this->option('turno'))
            : Turno::where('empresa_id', $empresa->id)->orderBy('id')->firstOrFail();
        $dias = $turno->dias()->get()->keyBy('dia_semana');
        $tipos = $permisos->tipos($empresa)->keyBy('clave');

        $empleados = Empleado::where('empresa_id', $empresa->id)->enAlta()
            ->when(! $this->option('todos'), fn ($q) => $q->whereNotNull('clave_externa'))
            ->where('fecha_alta', '<=', $desde->toDateString())
            ->orderByRaw('cast(numero_empleado as unsigned)')
            ->get();

        $this->info("{$empleados->count()} empleados · turno {$turno->nombre} · {$desde->toDateString()} al {$hasta->toDateString()}");

        $laborales = collect(CarbonPeriod::create($desde, $hasta))
            ->map(fn ($d) => CarbonImmutable::instance($d))
            ->filter(fn (CarbonImmutable $d) => (bool) $dias->get($d->isoWeekday())?->es_laboral)
            ->values();

        $resumen = ['omitidos' => 0, 'checadas' => 0, 'faltas' => 0, 'retardos' => 0, 'anticipadas' => 0, 'extra' => 0, 'permisos' => 0];
        $barra = $this->output->createProgressBar($empleados->count());

        foreach ($empleados->values() as $i => $empleado) {
            $barra->advance();

            if ($empleado->eventosAsistencia()->whereBetween('fecha_hora_evento', [$desde->utc(), $hasta->endOfDay()->utc()])->exists()) {
                $resumen['omitidos']++;

                continue;
            }

            $vigente = $empleado->asignacionTurnoVigente;
            if (! $vigente) {
                $turnos->asignar($empleado, ['turno_id' => $turno->id, 'fecha_inicio' => $desde->toDateString(), 'motivo' => self::MOTIVO], $rh);
            } elseif ($vigente->motivo === self::MOTIVO && $vigente->fecha_inicio->toDateString() > $desde->toDateString()
                && ! $empleado->asignacionesTurno()->where('id', '<>', $vigente->id)->exists()) {
                // El turno lo puso este comando para un periodo posterior: se adelanta para cubrir este.
                $vigente->update(['fecha_inicio' => $desde->toDateString()]);
            }

            // Algunos empleados con permisos (por posición en la lista, para que siempre toquen los mismos).
            $conPermiso = [];
            $permiso = fn (string $clave, int $primero, int $ultimo) => $laborales->count() > $ultimo ? [$clave, $laborales[$primero], $laborales[$ultimo]] : null;
            $plan = match (true) {
                $i % 20 === 3 => $permiso('VAC', 1, 2),
                $i % 35 === 7 => $permiso('PSG', 3, 3),
                $i % 45 === 11 => $permiso('INC', 0, 1),
                default => null,
            };
            if ($plan && $tipos->has($plan[0])) {
                [$clave, $inicio, $fin] = $plan;
                try {
                    $permisos->registrar($empleado, [
                        'tipo_permiso_id' => $tipos[$clave]->id, 'fecha_inicio' => $inicio->toDateString(), 'fecha_fin' => $fin->toDateString(),
                        'motivo' => self::MOTIVO,
                    ], $rh, autorizado: true);
                    foreach (CarbonPeriod::create($inicio, $fin) as $d) {
                        $conPermiso[$d->format('Y-m-d')] = true;
                    }
                    $resumen['permisos']++;
                } catch (Throwable $e) {
                    $this->newLine();
                    $this->warn("{$empleado->numero_empleado}: no se registró el permiso ({$e->getMessage()})");
                }
            }

            foreach ($laborales as $dia) {
                if (isset($conPermiso[$dia->toDateString()])) {
                    continue;
                }

                $dt = $dias->get($dia->isoWeekday());
                $entrada = $dia->setTimeFromTimeString($dt->hora_entrada);
                $salida = $dia->setTimeFromTimeString($dt->hora_salida);
                // Determinista por empleado y día.
                $r = crc32($empleado->id.'|'.$dia->toDateString()) % 100;
                $m = fn (int $base, int $rango) => $base + crc32("{$empleado->id}{$dia}{$base}") % max($rango, 1);

                [$llega, $sale] = match (true) {
                    $r < 4 => [null, null], // falta
                    $r < 13 => [$entrada->addMinutes($m(15, 70)), $salida->addMinutes($m(0, 10))], // retardo
                    $r < 18 => [$entrada->subMinutes($m(0, 10)), $salida->subMinutes($m(40, 120))], // salida anticipada
                    $r < 30 => [$entrada->subMinutes($m(0, 15)), $salida->addMinutes($m(70, 150))], // horas extra
                    default => [$entrada->subMinutes($m(0, 15)), $salida->addMinutes($m(0, 15))],
                };

                match (true) {
                    $r < 4 => $resumen['faltas']++,
                    $r < 13 => $resumen['retardos']++,
                    $r < 18 => $resumen['anticipadas']++,
                    $r < 30 => $resumen['extra']++,
                    default => null,
                };

                if ($llega === null) {
                    continue;
                }

                foreach (['entrada' => $llega, 'salida' => $sale] as $tipo => $momento) {
                    $eventos->registrarManual($empresa, $empleado, [
                        'tipo' => $tipo, 'fecha_hora' => $momento->format('Y-m-d H:i:s'), 'motivo' => self::MOTIVO,
                    ], $rh);
                    $resumen['checadas']++;
                }
            }
        }

        $barra->finish();
        $this->newLine();

        // Cierra el periodo (faltas de los días sin checadas) como el cálculo nocturno.
        $this->info('Calculando el periodo…');
        $calculo->procesar($calculo->iniciar($empresa, $desde->toDateString(), $hasta->toDateString(), motivo: self::MOTIVO, usuario: $rh));

        // Autoriza dos de cada tres días con extra (uno parcial); el resto queda sin autorizar para ver el aviso.
        $autorizadas = 0;
        Jornada::vigentes()->where('empresa_id', $empresa->id)->whereIn('empleado_id', $empleados->pluck('id'))
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->where('minuto_extra_calculado', '>', 0)->whereNull('minuto_extra_autorizado')
            ->get()
            ->each(function (Jornada $j) use ($extra, $rh, &$autorizadas) {
                $r = crc32("extra{$j->empleado_id}{$j->fecha}") % 3;
                if ($r === 2) {
                    return;
                }
                $minutos = $r === 0 ? $j->minuto_extra_calculado : min($j->minuto_extra_calculado, max(30, intdiv($j->minuto_extra_calculado, 2)));
                try {
                    $solicitud = $extra->solicitar($j, $j->minuto_extra_calculado, self::MOTIVO, $rh);
                    $r === 0
                        ? $extra->revisar($solicitud, 'aprobar', null, null, $rh)
                        : $extra->revisar($solicitud, 'parcial', $minutos, 'Prueba: autorización parcial', $rh);
                } catch (Throwable) {
                    // Periodos de hace más de 30 días ya no se pueden solicitar: se deja autorizado como lo haría el servicio.
                    $j->update(['minuto_extra_autorizado' => $minutos]);
                }
                $autorizadas++;
            });

        $this->table(['Concepto', 'Cantidad'], [
            ['Empleados omitidos (ya tenían checadas)', $resumen['omitidos']],
            ['Checadas registradas', $resumen['checadas']],
            ['Días de falta', $resumen['faltas']],
            ['Días con retardo', $resumen['retardos']],
            ['Días con salida anticipada', $resumen['anticipadas']],
            ['Días con horas extra', $resumen['extra']],
            ['Extra autorizado (días)', $autorizadas],
            ['Permisos (vacaciones, sin goce, incapacidad)', $resumen['permisos']],
        ]);

        return self::SUCCESS;
    }
}
