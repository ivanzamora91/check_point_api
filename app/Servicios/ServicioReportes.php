<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empresa;
use App\Reportes\AsistenciaDiaria;
use App\Reportes\Auditoria;
use App\Reportes\ConcentradoAsistencia;
use App\Reportes\ContextoReporte;
use App\Reportes\FaltasAusencias;
use App\Reportes\Incidencias;
use App\Reportes\JornadasIncompletas;
use App\Reportes\RegistrosChecada;
use App\Reportes\Reporte;
use App\Reportes\Retardos;
use App\Reportes\SaldosVacaciones;
use App\Reportes\TiempoExtra;
use App\Reportes\VacacionesPeriodo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Catálogo de reportes y su ejecución con filtros y ámbito. La salida es la misma para la vista web,
 * Excel y PDF; la vista se corta en MAXIMO_VISTA filas (para más, exportar).
 */
class ServicioReportes
{
    public const MAXIMO_VISTA = 1000;

    public const MAXIMO_EXPORTACION = 50000;

    private const REPORTES = [
        AsistenciaDiaria::class, ConcentradoAsistencia::class, Retardos::class, FaltasAusencias::class, JornadasIncompletas::class,
        TiempoExtra::class, Incidencias::class, RegistrosChecada::class, Auditoria::class, SaldosVacaciones::class, VacacionesPeriodo::class,
    ];

    /** @return array<string, Reporte> */
    public function catalogo(): array
    {
        return collect(self::REPORTES)
            ->map(fn (string $clase) => new $clase)
            ->keyBy(fn (Reporte $r) => $r->clave())
            ->all();
    }

    public function reporte(string $clave): Reporte
    {
        return $this->catalogo()[$clave] ?? throw new ErrorNegocio('REPORTE_INEXISTENTE', 'El reporte no existe.', 404);
    }

    /**
     * @param  Collection<int, Empresa>  $empresas
     * @param  Builder  $empleados  empleados visibles (con ámbito); aquí se agregan los filtros de organización
     */
    public function contexto(Reporte $reporte, Collection $empresas, Builder $empleados, array $datos): ContextoReporte
    {
        $aplica = fn (string $filtro) => in_array($filtro, $reporte->filtros(), true) ? ($datos[$filtro] ?? null) : null;

        $empleados = $empleados
            ->when($aplica('division_id'), fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('division_id', $id)))
            ->when($aplica('departamento_id'), fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->when($aplica('puesto_id'), fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('puesto_id', $id)))
            ->when($aplica('empleado_id'), fn ($q, $id) => $q->whereKey($id))
            ->select('empleados.id');

        return new ContextoReporte(
            $empresas->keyBy('id'),
            $empleados,
            $datos['desde'],
            $datos['hasta'],
            collect(['turno_id', 'incidencia_tipo', 'incidencia_estatus'])
                ->mapWithKeys(fn ($f) => [$f => $aplica($f)])
                ->filter()
                ->all(),
        );
    }

    /**
     * @return array{columnas: array<string, array{0: string, 1: string}>, filas: list<array<string, mixed>>, truncado: bool}
     */
    public function generar(Reporte $reporte, ContextoReporte $contexto, int $limite = self::MAXIMO_VISTA): array
    {
        $columnas = $reporte->columnas($contexto);
        $filas = [];
        $truncado = false;

        foreach ($reporte->filas($contexto) as $fila) {
            if (count($filas) === $limite) {
                $truncado = true;
                break;
            }
            // Sólo las columnas del reporte, en su orden.
            $filas[] = array_map(fn ($clave) => $fila[$clave] ?? null, array_combine(array_keys($columnas), array_keys($columnas)));
        }

        return ['columnas' => $columnas, 'filas' => $filas, 'truncado' => $truncado];
    }
}
