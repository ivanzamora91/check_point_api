<?php

namespace App\Reportes;

use App\Models\Empleado;
use App\Models\Jornada;
use Illuminate\Database\Eloquent\Builder;

/** Jornadas vigentes del periodo para los empleados visibles, en orden de fecha y número de empleado. */
trait ConsultaJornadas
{
    protected function jornadas(ContextoReporte $contexto): Builder
    {
        return Jornada::query()
            ->vigentes()
            ->whereIn('empresa_id', $contexto->idsEmpresas())
            ->whereIn('empleado_id', $contexto->empleados)
            ->whereBetween('fecha', [$contexto->desde, $contexto->hasta])
            ->when($contexto->filtro('turno_id'), fn ($q, $id) => $q->where('turno_id', $id))
            ->with('empleado.asignacionVigente.departamento', 'turno')
            ->orderBy('fecha')
            ->orderBy(Empleado::select('numero_empleado')->whereColumn('empleados.id', 'jornadas.empleado_id'))
            ->orderBy('id');
    }

    protected function empresa(ContextoReporte $contexto, int $empresaId): string
    {
        return $contexto->empresas[$empresaId]->nombre;
    }
}
