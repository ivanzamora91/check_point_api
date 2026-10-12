<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Models\Empleado;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Restringe empleados a los departamentos del ámbito del usuario (p. ej. un supervisor sólo ve su área).
 * Un empleado pertenece al área de su asignación vigente o, si está de baja, de su última asignación.
 */
trait AplicaAmbito
{
    protected function filtrarPorAmbito(Builder $consulta, Request $request, Empresa $empresa): Builder
    {
        $departamentos = $request->user()->departamentosPermitidos($empresa->id);

        if ($departamentos === null) {
            return $consulta;
        }

        return $consulta->where(fn ($q) => $q
            ->whereHas('asignaciones', fn ($a) => $a->whereNull('fecha_fin')->whereIn('departamento_id', $departamentos))
            ->orWhere(fn ($q) => $q
                ->where('estatus', Empleado::BAJA)
                ->whereHas('asignaciones', fn ($a) => $a
                    ->whereColumn('asignaciones_laborales.fecha_fin', 'empleados.fecha_baja')
                    ->whereIn('departamento_id', $departamentos))));
    }

    /** 404 si el empleado está fuera del ámbito: no se revela que existe. */
    protected function asegurarEnAmbito(Request $request, Empresa $empresa, Empleado $empleado): void
    {
        $visible = $this->filtrarPorAmbito(Empleado::whereKey($empleado->id), $request, $empresa)->exists();

        abort_unless($visible, 404);
    }

    /** Un usuario con ámbito sólo puede asignar empleados a departamentos de su ámbito. */
    protected function asegurarDepartamentoEnAmbito(Request $request, Empresa $empresa, ?int $departamentoId): void
    {
        $departamentos = $request->user()->departamentosPermitidos($empresa->id);

        abort_if($departamentos !== null && ! in_array($departamentoId, $departamentos, true), 403);
    }
}
