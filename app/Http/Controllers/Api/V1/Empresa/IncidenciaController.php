<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Resources\IncidenciaResource;
use App\Models\Empresa;
use App\Models\Incidencia;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Incidencias del motor: consulta por ámbito y su atención (justificar, resolver, descartar). */
class IncidenciaController extends Controller
{
    use AplicaAmbito;

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'tipo' => ['nullable', Rule::in(Incidencia::TIPOS)],
            'estatus' => ['nullable', Rule::in([Incidencia::ABIERTA, Incidencia::JUSTIFICADA, Incidencia::RESUELTA, Incidencia::DESCARTADA, 'todas'])],
            'departamento_id' => ['nullable', 'integer'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        $hasta = $datos['hasta'] ?? $hoy->toDateString();
        $desde = $datos['desde'] ?? $hoy->subDays(30)->toDateString();
        $estatus = $datos['estatus'] ?? Incidencia::ABIERTA;

        $empleados = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)
            ->when($datos['departamento_id'] ?? null, fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->select('id');

        $consulta = $empresa->incidencias()
            ->whereIn('empleado_id', $empleados)
            ->whereBetween('fecha', [$desde, $hasta])
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id))
            ->when($datos['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo));

        $abiertas = (clone $consulta)->where('estatus', Incidencia::ABIERTA)->count();

        $incidencias = $consulta
            ->when($estatus !== 'todas', fn ($q) => $q->where('estatus', $estatus))
            ->with('empresa', 'empleado', 'resolutor')
            ->orderByDesc('fecha')
            ->orderBy('id')
            ->paginate(50);

        return IncidenciaResource::collection($incidencias)->additional(['meta' => [
            'desde' => $desde,
            'hasta' => $hasta,
            'abiertas' => $abiertas,
        ]]);
    }

    public function resolver(Request $request, Empresa $empresa, Incidencia $incidencia): IncidenciaResource
    {
        $this->asegurarEnAmbito($request, $empresa, $incidencia->empleado);
        $datos = $request->validate([
            'estatus' => ['required', Rule::in([Incidencia::JUSTIFICADA, Incidencia::RESUELTA, Incidencia::DESCARTADA, Incidencia::ABIERTA])],
            'comentario' => ['nullable', 'required_unless:estatus,'.Incidencia::ABIERTA, 'string', 'max:255'],
        ]);

        $reabrir = $datos['estatus'] === Incidencia::ABIERTA;

        $incidencia->update([
            'estatus' => $datos['estatus'],
            'resuelto_por' => $reabrir ? null : $request->user()->id,
            'fecha_resolucion' => $reabrir ? null : CarbonImmutable::now('UTC'),
            'comentario_resolucion' => $reabrir ? null : $datos['comentario'],
        ]);

        return IncidenciaResource::make($incidencia->load('empresa', 'empleado', 'resolutor'));
    }
}
