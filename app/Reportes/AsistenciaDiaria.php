<?php

namespace App\Reportes;

use App\Models\Jornada;

/** Entradas, salidas, horas trabajadas y estado de cada jornada. */
class AsistenciaDiaria extends Reporte
{
    use ConsultaJornadas;

    public const ESTATUS = [
        'completa' => 'Completa', 'incompleta' => 'Incompleta', 'en_curso' => 'En curso', 'en_revision' => 'En revisión',
        'ausencia' => 'Falta', 'descanso' => 'Descanso', 'festivo' => 'Festivo', 'permiso' => 'Permiso', 'sin_turno' => 'Sin turno',
    ];

    public function clave(): string
    {
        return 'asistencia-diaria';
    }

    public function titulo(): string
    {
        return 'Asistencia diaria';
    }

    public function descripcion(): string
    {
        return 'Entradas, salidas, horas trabajadas y estado de la jornada de cada día.';
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha' => ['Fecha', 'fecha'],
            ...self::columnasEmpleado(),
            'turno' => ['Turno', 'texto'],
            'programado' => ['Horario', 'texto'],
            'entrada' => ['Entrada', 'hora'],
            'salida' => ['Salida', 'hora'],
            'trabajado' => ['Trabajado', 'duracion'],
            'retardo' => ['Retardo (min)', 'numero'],
            'extra' => ['Extra', 'duracion'],
            'estatus' => ['Estado', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        foreach (self::recorrer($this->jornadas($contexto)) as $j) {
            /** @var Jornada $j */
            $zona = $contexto->zona($j->empresa_id);

            yield [
                'empresa' => $this->empresa($contexto, $j->empresa_id),
                'fecha' => self::fecha($j->fecha),
                ...self::empleado($j->empleado),
                'turno' => $j->turno?->nombre ?? $j->detalle,
                'programado' => $j->entrada_programada ? self::hora($j->entrada_programada, $zona).'–'.self::hora($j->salida_programada, $zona) : null,
                'entrada' => self::hora($j->entrada_real, $zona),
                'salida' => self::hora($j->salida_real, $zona),
                'trabajado' => self::duracion($j->minuto_neto),
                'retardo' => $j->minuto_retardo ?: null,
                'extra' => $j->minuto_extra_calculado ? self::duracion($j->minuto_extra_calculado) : null,
                'estatus' => self::ESTATUS[$j->estatus] ?? $j->estatus,
            ];
        }
    }
}
