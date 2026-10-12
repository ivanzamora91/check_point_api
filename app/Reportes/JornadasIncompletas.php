<?php

namespace App\Reportes;

use App\Models\Incidencia;
use App\Models\Jornada;

/** Jornadas con checadas faltantes o pendientes de revisión. */
class JornadasIncompletas extends Reporte
{
    use ConsultaJornadas;

    public function clave(): string
    {
        return 'incompletas';
    }

    public function titulo(): string
    {
        return 'Jornadas incompletas';
    }

    public function descripcion(): string
    {
        return 'Días con registros faltantes (entrada o salida) o con checadas en revisión.';
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha' => ['Fecha', 'fecha'],
            ...self::columnasEmpleado(),
            'entrada' => ['Entrada', 'hora'],
            'salida' => ['Salida', 'hora'],
            'problema' => ['Problema', 'texto'],
            'estatus' => ['Estado', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $consulta = $this->jornadas($contexto)
            ->where(fn ($q) => $q->whereIn('estatus', [Jornada::INCOMPLETA, Jornada::EN_REVISION])->orWhere('tiene_pendiente', true))
            ->with('incidencias');

        foreach (self::recorrer($consulta) as $j) {
            /** @var Jornada $j */
            $zona = $contexto->zona($j->empresa_id);
            $faltante = $j->incidencias->firstWhere('tipo', Incidencia::CHECADA_FALTANTE);

            yield [
                'empresa' => $this->empresa($contexto, $j->empresa_id),
                'fecha' => self::fecha($j->fecha),
                ...self::empleado($j->empleado),
                'entrada' => self::hora($j->entrada_real, $zona),
                'salida' => self::hora($j->salida_real, $zona),
                'problema' => collect([
                    $faltante?->descripcion,
                    $j->tiene_pendiente ? 'Tiene checadas en revisión.' : null,
                ])->filter()->implode(' '),
                'estatus' => AsistenciaDiaria::ESTATUS[$j->estatus] ?? $j->estatus,
            ];
        }
    }
}
