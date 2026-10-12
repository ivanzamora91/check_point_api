<?php

namespace App\Reportes;

use App\Models\Incidencia;
use App\Models\Jornada;

/** Faltas detectadas y ausencias justificadas por permisos, con su atención. */
class FaltasAusencias extends Reporte
{
    use ConsultaJornadas;

    public function clave(): string
    {
        return 'faltas';
    }

    public function titulo(): string
    {
        return 'Faltas y ausencias';
    }

    public function descripcion(): string
    {
        return 'Faltas detectadas por el cálculo y ausencias cubiertas por permisos, con su justificación.';
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha' => ['Fecha', 'fecha'],
            ...self::columnasEmpleado(),
            'tipo' => ['Tipo', 'texto'],
            'goce' => ['Con goce', 'texto'],
            'estatus' => ['Estado', 'texto'],
            'comentario' => ['Justificación / motivo', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $consulta = $this->jornadas($contexto)
            ->whereIn('estatus', [Jornada::AUSENCIA, Jornada::PERMISO])
            ->with('permiso.tipo', 'incidencias.resolutor');

        foreach (self::recorrer($consulta) as $j) {
            /** @var Jornada $j */
            $falta = $j->incidencias->firstWhere('tipo', Incidencia::FALTA);

            yield [
                'empresa' => $this->empresa($contexto, $j->empresa_id),
                'fecha' => self::fecha($j->fecha),
                ...self::empleado($j->empleado),
                'tipo' => $j->estatus === Jornada::PERMISO ? ($j->permiso?->tipo?->nombre ?? 'Permiso') : 'Falta',
                'goce' => $j->estatus === Jornada::PERMISO ? ($j->permiso?->tipo?->es_con_goce ? 'Sí' : 'No') : 'No',
                'estatus' => $j->estatus === Jornada::PERMISO ? 'Autorizado' : ucfirst($falta?->estatus ?? 'abierta'),
                'comentario' => $j->estatus === Jornada::PERMISO
                    ? $j->permiso?->motivo
                    : ($falta?->comentario_resolucion ? "{$falta->resolutor?->nombre}: {$falta->comentario_resolucion}" : null),
            ];
        }
    }
}
