<?php

namespace App\Reportes;

use App\Models\Empleado;

/** Minutos de retraso y frecuencia por empleado (los más frecuentes primero). */
class Retardos extends Reporte
{
    use ConsultaJornadas;

    public function clave(): string
    {
        return 'retardos';
    }

    public function titulo(): string
    {
        return 'Retardos';
    }

    public function descripcion(): string
    {
        return 'Frecuencia y minutos de retraso por empleado, con el detalle de los días.';
    }

    protected function columnasPropias(): array
    {
        return [
            ...self::columnasEmpleado(),
            'frecuencia' => ['Retardos', 'numero'],
            'minutos' => ['Minutos totales', 'numero'],
            'promedio' => ['Promedio (min)', 'numero'],
            'maximo' => ['Máximo (min)', 'numero'],
            'dias' => ['Días', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $retardos = $this->jornadas($contexto)
            ->where('minuto_retardo', '>', 0)
            ->setEagerLoads([])
            ->get(['id', 'empresa_id', 'empleado_id', 'fecha', 'minuto_retardo'])
            ->groupBy('empleado_id');

        $empleados = Empleado::whereIn('id', $retardos->keys())->with('asignacionVigente.departamento')->get()->keyBy('id');

        $filas = $retardos->map(function ($jornadas, $empleadoId) use ($empleados, $contexto) {
            $minutos = $jornadas->sum('minuto_retardo');

            return [
                'empresa' => $this->empresa($contexto, $jornadas->first()->empresa_id),
                ...self::empleado($empleados[$empleadoId]),
                'frecuencia' => $jornadas->count(),
                'minutos' => $minutos,
                'promedio' => (int) round($minutos / $jornadas->count()),
                'maximo' => $jornadas->max('minuto_retardo'),
                'dias' => $jornadas->map(fn ($j) => $j->fecha->format('d/m').' ('.$j->minuto_retardo.')')->implode(', '),
            ];
        });

        return $filas->sortBy([['frecuencia', 'desc'], ['minutos', 'desc']])->values()->all();
    }
}
