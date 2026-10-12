<?php

namespace App\Reportes;

use App\Models\Empleado;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un reporte: metadatos, columnas y las filas ya listas para mostrarse (fechas dd/mm/aaaa, horas en la zona
 * de cada empresa, duraciones h:mm). La misma salida alimenta la vista web, Excel y PDF.
 */
abstract class Reporte
{
    /** Tipos de columna: texto | numero | duracion (h:mm) | fecha | hora | fecha_hora (alineación en web/PDF). */
    public const FILTROS_ORGANIZACION = ['division_id', 'departamento_id', 'puesto_id', 'empleado_id'];

    abstract public function clave(): string;

    abstract public function titulo(): string;

    abstract public function descripcion(): string;

    /** @return array<string, array{0: string, 1: string}> clave => [etiqueta, tipo] */
    abstract protected function columnasPropias(): array;

    /** @return iterable<array<string, mixed>> */
    abstract public function filas(ContextoReporte $contexto): iterable;

    /** Permiso adicional al de reportes, si lo hay. */
    public function permiso(): string
    {
        return 'reportes.ver';
    }

    /** Filtros que aplican además del periodo. */
    public function filtros(): array
    {
        return [...self::FILTROS_ORGANIZACION, 'turno_id'];
    }

    /** Columna Empresa al inicio cuando el reporte abarca varias. */
    public function columnas(ContextoReporte $contexto): array
    {
        return $contexto->variasEmpresas()
            ? ['empresa' => ['Empresa', 'texto'], ...$this->columnasPropias()]
            : $this->columnasPropias();
    }

    // ── Formato común ─────────────────────────────────────────────────────

    protected static function fecha(?CarbonInterface $fecha): ?string
    {
        return $fecha?->format('d/m/Y');
    }

    protected static function hora(?CarbonInterface $momento, string $zona): ?string
    {
        return $momento?->setTimezone($zona)->format('H:i');
    }

    protected static function fechaHora(?CarbonInterface $momento, string $zona): ?string
    {
        return $momento?->setTimezone($zona)->format('d/m/Y H:i');
    }

    /** 525 → "8:45". */
    protected static function duracion(?int $minutos): string
    {
        $minutos = (int) $minutos;

        return intdiv($minutos, 60).':'.str_pad((string) ($minutos % 60), 2, '0', STR_PAD_LEFT);
    }

    protected static function empleado(Empleado $empleado): array
    {
        return [
            'numero_empleado' => $empleado->numero_empleado,
            'empleado' => $empleado->nombreCompleto(),
            'departamento' => $empleado->asignacionVigente?->departamento?->nombre,
        ];
    }

    protected static function columnasEmpleado(): array
    {
        return [
            'numero_empleado' => ['Número', 'texto'],
            'empleado' => ['Empleado', 'texto'],
            'departamento' => ['Departamento', 'texto'],
        ];
    }

    protected static function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /**
     * Recorre una consulta grande en orden con UNA sola consulta (cursor) y carga sus relaciones por bloques.
     * lazy() pagina con OFFSET y repite el ORDER BY completo en cada página: con decenas de miles de filas
     * eso multiplicaba el tiempo.
     *
     * @return \Generator<int, Model>
     */
    protected static function recorrer(Builder $consulta, int $bloque = 500): \Generator
    {
        $relaciones = $consulta->getEagerLoads();

        foreach ($consulta->setEagerLoads([])->cursor()->chunk($bloque) as $grupo) {
            $modelos = $consulta->getModel()->newCollection($grupo->values()->all());
            $modelos->load($relaciones);

            yield from $modelos;
        }
    }
}
