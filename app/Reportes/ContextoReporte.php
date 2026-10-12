<?php

namespace App\Reportes;

use App\Models\Empresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lo que comparte cualquier reporte: empresas incluidas, empleados visibles (ya con ámbito y filtros de
 * organización aplicados), periodo y filtros específicos.
 */
final readonly class ContextoReporte
{
    /**
     * @param  Collection<int, Empresa>  $empresas  por id
     * @param  Builder  $empleados  subconsulta de ids de empleados visibles
     * @param  array<string, mixed>  $filtros  turno_id, incidencia_tipo, incidencia_estatus…
     */
    public function __construct(
        public Collection $empresas,
        public Builder $empleados,
        public string $desde,
        public string $hasta,
        public array $filtros = [],
    ) {}

    public function variasEmpresas(): bool
    {
        return $this->empresas->count() > 1;
    }

    public function idsEmpresas(): array
    {
        return $this->empresas->keys()->all();
    }

    public function zona(int $empresaId): string
    {
        return $this->empresas[$empresaId]->zona_horaria;
    }

    /** Límites del periodo en UTC según la zona de la empresa (para columnas fecha-hora). */
    public function limitesUtc(int $empresaId): array
    {
        $zona = $this->zona($empresaId);

        return [
            CarbonImmutable::parse($this->desde, $zona)->startOfDay()->utc(),
            CarbonImmutable::parse($this->hasta, $zona)->endOfDay()->utc(),
        ];
    }

    public function filtro(string $clave): mixed
    {
        return $this->filtros[$clave] ?? null;
    }
}
