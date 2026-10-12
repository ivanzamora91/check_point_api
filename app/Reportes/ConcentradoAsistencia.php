<?php

namespace App\Reportes;

use App\Models\Empleado;
use App\Models\Jornada;

/** Resultados por empleado en el periodo: días, asistencias, faltas, retardos, horas y tiempo extra. */
class ConcentradoAsistencia extends Reporte
{
    use ConsultaJornadas;

    public function clave(): string
    {
        return 'concentrado';
    }

    public function titulo(): string
    {
        return 'Concentrado de asistencia';
    }

    public function descripcion(): string
    {
        return 'Resultados por empleado en el periodo, útil para prenómina.';
    }

    protected function columnasPropias(): array
    {
        return [
            ...self::columnasEmpleado(),
            'dias_laborales' => ['Días laborales', 'numero'],
            'asistencias' => ['Asistencias', 'numero'],
            'faltas' => ['Faltas', 'numero'],
            'permisos' => ['Permisos', 'numero'],
            'retardos' => ['Retardos', 'numero'],
            'minutos_retardo' => ['Min. retardo', 'numero'],
            'trabajado' => ['Horas trabajadas', 'duracion'],
            'extra_calculado' => ['Extra calculado', 'duracion'],
            'extra_autorizado' => ['Extra autorizado', 'duracion'],
            'descanso_trabajado' => ['Descansos/festivos trabajados', 'numero'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $totales = $this->jornadas($contexto)
            ->reorder()
            ->setEagerLoads([])
            ->select('empleado_id', 'empresa_id')
            ->selectRaw("sum(tipo_dia = 'laboral') as dias_laborales")
            ->selectRaw("sum(estatus in ('completa', 'incompleta', 'en_curso')) as asistencias")
            ->selectRaw("sum(estatus = 'ausencia') as faltas")
            ->selectRaw("sum(estatus = 'permiso') as permisos")
            ->selectRaw('sum(minuto_retardo > 0) as retardos')
            ->selectRaw('sum(minuto_retardo) as minutos_retardo')
            ->selectRaw('sum(minuto_neto) as trabajado')
            ->selectRaw('sum(minuto_extra_calculado) as extra_calculado')
            ->selectRaw('sum(coalesce(minuto_extra_autorizado, 0)) as extra_autorizado')
            ->selectRaw("sum(tipo_dia in ('descanso', 'festivo') and minuto_neto > 0) as descanso_trabajado")
            ->groupBy('empleado_id', 'empresa_id')
            ->get();

        $empleados = Empleado::whereIn('id', $totales->pluck('empleado_id'))
            ->with('asignacionVigente.departamento')
            ->get()
            ->keyBy('id')
            ->sortBy('numero_empleado', SORT_NATURAL);

        $porEmpleado = $totales->keyBy('empleado_id');

        foreach ($empleados as $empleado) {
            /** @var Jornada $t */
            $t = $porEmpleado[$empleado->id];

            yield [
                'empresa' => $this->empresa($contexto, $t->empresa_id),
                ...self::empleado($empleado),
                'dias_laborales' => (int) $t->dias_laborales,
                'asistencias' => (int) $t->asistencias,
                'faltas' => (int) $t->faltas,
                'permisos' => (int) $t->permisos,
                'retardos' => (int) $t->retardos,
                'minutos_retardo' => (int) $t->minutos_retardo,
                'trabajado' => self::duracion((int) $t->trabajado),
                'extra_calculado' => self::duracion((int) $t->extra_calculado),
                'extra_autorizado' => self::duracion((int) $t->extra_autorizado),
                'descanso_trabajado' => (int) $t->descanso_trabajado,
            ];
        }
    }
}
