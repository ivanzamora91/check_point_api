<?php

namespace App\Reportes;

use App\Models\Jornada;
use App\Models\SolicitudTiempoExtra;

/** Por día: extra calculado, solicitado y autorizado, con quién lo autorizó. */
class TiempoExtra extends Reporte
{
    use ConsultaJornadas;

    private const ESTATUS = [
        'pendiente' => 'Pendiente', 'aprobada' => 'Autorizada', 'parcial' => 'Autorizada parcial',
        'rechazada' => 'Rechazada', 'cancelada' => 'Retirada',
    ];

    public function clave(): string
    {
        return 'tiempo-extra';
    }

    public function titulo(): string
    {
        return 'Tiempo extra';
    }

    public function descripcion(): string
    {
        return 'Minutos calculados, solicitados y autorizados por día.';
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha' => ['Fecha', 'fecha'],
            ...self::columnasEmpleado(),
            'tipo_dia' => ['Día', 'texto'],
            'calculado' => ['Calculado', 'duracion'],
            'solicitado' => ['Solicitado', 'duracion'],
            'autorizado' => ['Autorizado', 'duracion'],
            'estatus' => ['Solicitud', 'texto'],
            'reviso' => ['Revisó', 'texto'],
            'motivo' => ['Motivo', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $jornadas = $this->jornadas($contexto)->where('minuto_extra_calculado', '>', 0);

        // La solicitud más reciente de cada empleado y día (keyBy conserva la última).
        $solicitudes = SolicitudTiempoExtra::whereIn('empresa_id', $contexto->idsEmpresas())
            ->whereBetween('fecha', [$contexto->desde, $contexto->hasta])
            ->with('revisor')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (SolicitudTiempoExtra $s) => $s->empleado_id.'|'.$s->fecha->toDateString());

        foreach (self::recorrer($jornadas) as $j) {
            /** @var Jornada $j */
            $solicitud = $solicitudes->get($j->empleado_id.'|'.$j->fecha->toDateString());

            yield [
                'empresa' => $this->empresa($contexto, $j->empresa_id),
                'fecha' => self::fecha($j->fecha),
                ...self::empleado($j->empleado),
                'tipo_dia' => ['laboral' => 'Laboral', 'descanso' => 'Descanso', 'festivo' => 'Festivo'][$j->tipo_dia] ?? 'Sin turno',
                'calculado' => self::duracion($j->minuto_extra_calculado),
                'solicitado' => $solicitud ? self::duracion($solicitud->minuto_solicitado) : null,
                'autorizado' => $j->minuto_extra_autorizado !== null ? self::duracion($j->minuto_extra_autorizado) : null,
                'estatus' => $solicitud ? self::ESTATUS[$solicitud->estatus] : 'Sin solicitar',
                'reviso' => $solicitud?->revisor?->nombre,
                'motivo' => $solicitud?->motivo,
            ];
        }
    }
}
