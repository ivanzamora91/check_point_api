<?php

namespace App\Servicios;

use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Models\Incidencia;
use App\Models\Jornada;
use App\Models\PermisoLaboral;
use App\Models\SolicitudTiempoExtra;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Indicadores para los tableros: lo que pasa hoy (en tiempo real, desde las checadas), cómo cerró ayer,
 * la tendencia de dos semanas y lo que hay por atender. Siempre dentro de los empleados visibles.
 */
class ServicioTableros
{
    /** @param  Builder  $empleados  empleados visibles de la empresa (ámbito) */
    public function empresa(Empresa $empresa, Builder $empleados, bool $detalle = true): array
    {
        $zona = $empresa->zona_horaria;
        $ahora = CarbonImmutable::now('UTC');
        $hoy = $ahora->setTimezone($zona);
        $ids = fn () => (clone $empleados)->select('empleados.id');

        $eventosHoy = EventoAsistencia::where('empresa_id', $empresa->id)
            ->whereIn('empleado_id', $ids())
            ->validos()
            ->whereBetween('fecha_hora_evento', [$hoy->startOfDay()->utc(), $ahora]);

        // Presentes: su última checada de las últimas 18 h no es una salida.
        $presentes = EventoAsistencia::where('empresa_id', $empresa->id)
            ->whereIn('empleado_id', $ids())
            ->validos()
            ->where('fecha_hora_evento', '>=', $ahora->subHours(ServicioEventoAsistencia::HORAS_JORNADA))
            ->orderBy('fecha_hora_evento')
            ->get(['empleado_id', 'tipo'])
            ->groupBy('empleado_id')
            ->filter(fn ($eventos) => $eventos->last()->tipo !== EventoAsistencia::SALIDA)
            ->count();

        $jornadas = fn () => Jornada::where('empresa_id', $empresa->id)->vigentes()->whereIn('empleado_id', $ids());
        $ayer = $hoy->subDay()->toDateString();
        $cierreAyer = $jornadas()->whereDate('fecha', $ayer)->toBase()
            ->selectRaw("sum(estatus in ('completa', 'incompleta')) as asistencias, sum(estatus = 'ausencia') as faltas")
            ->selectRaw("sum(minuto_retardo > 0) as retardos, sum(estatus = 'permiso') as permisos, sum(estatus = 'incompleta') as incompletas")
            ->first();

        $resumen = [
            'empresa' => ['id' => $empresa->id, 'nombre' => $empresa->nombre, 'clave' => $empresa->clave],
            'hora' => $hoy->toIso8601String(),
            'hoy' => [
                'empleados_activos' => Empleado::whereIn('id', $ids())->where('estatus', Empleado::ALTA)->count(),
                'checaron' => (clone $eventosHoy)->distinct()->count('empleado_id'),
                'presentes' => $presentes,
                'retardos' => $jornadas()->whereDate('fecha', $hoy->toDateString())->where('minuto_retardo', '>', 0)->count(),
                'con_permiso' => PermisoLaboral::whereIn('empleado_id', $ids())->where('estatus', PermisoLaboral::AUTORIZADO)
                    ->enRango($hoy->toDateString(), $hoy->toDateString())->count(),
            ],
            'ayer' => [
                'fecha' => $ayer,
                'asistencias' => (int) ($cierreAyer->asistencias ?? 0),
                'faltas' => (int) ($cierreAyer->faltas ?? 0),
                'retardos' => (int) ($cierreAyer->retardos ?? 0),
                'permisos' => (int) ($cierreAyer->permisos ?? 0),
                'incompletas' => (int) ($cierreAyer->incompletas ?? 0),
            ],
            'pendientes' => [
                'checadas_en_revision' => EventoAsistencia::where('empresa_id', $empresa->id)->whereIn('empleado_id', $ids())
                    ->where('estatus', EventoAsistencia::PENDIENTE)->count(),
                'incidencias_abiertas' => Incidencia::where('empresa_id', $empresa->id)->whereIn('empleado_id', $ids())
                    ->where('estatus', Incidencia::ABIERTA)->count(),
                'permisos_por_autorizar' => PermisoLaboral::where('empresa_id', $empresa->id)->whereIn('empleado_id', $ids())
                    ->where('estatus', PermisoLaboral::PENDIENTE)->count(),
                'tiempo_extra_por_autorizar' => SolicitudTiempoExtra::where('empresa_id', $empresa->id)->whereIn('empleado_id', $ids())
                    ->where('estatus', SolicitudTiempoExtra::PENDIENTE)->count(),
            ],
        ];

        if (! $detalle) {
            return $resumen;
        }

        $desde = $hoy->subDays(14)->toDateString();
        $tendencia = $jornadas()->whereBetween('fecha', [$desde, $ayer])->toBase()
            ->select('fecha')
            ->selectRaw("sum(estatus in ('completa', 'incompleta')) as asistencias, sum(estatus = 'ausencia') as faltas")
            ->selectRaw("sum(minuto_retardo > 0) as retardos, sum(estatus = 'permiso') as permisos")
            ->groupBy('fecha')
            ->orderBy('fecha')
            ->get()
            ->map(fn ($d) => [
                'fecha' => substr((string) $d->fecha, 0, 10),
                'asistencias' => (int) $d->asistencias,
                'faltas' => (int) $d->faltas,
                'retardos' => (int) $d->retardos,
                'permisos' => (int) $d->permisos,
            ]);

        $topRetardos = $jornadas()->whereDate('fecha', '>=', $hoy->subDays(30)->toDateString())->where('minuto_retardo', '>', 0)
            ->toBase()
            ->select('empleado_id')
            ->selectRaw('count(*) as frecuencia, sum(minuto_retardo) as minutos')
            ->groupBy('empleado_id')
            ->orderByDesc('frecuencia')
            ->orderByDesc('minutos')
            ->limit(5)
            ->get();
        $nombres = Empleado::whereIn('id', $topRetardos->pluck('empleado_id'))->get()->keyBy('id');

        return [
            ...$resumen,
            'tendencia' => $tendencia,
            'retardos_frecuentes' => $topRetardos->map(fn ($r) => [
                'empleado' => [
                    'id' => $r->empleado_id,
                    'numero_empleado' => $nombres[$r->empleado_id]?->numero_empleado,
                    'nombre' => $nombres[$r->empleado_id]?->nombreCompleto(),
                ],
                'frecuencia' => (int) $r->frecuencia,
                'minutos' => (int) $r->minutos,
            ]),
        ];
    }
}
