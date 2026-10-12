<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Resources\JornadaResource;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Jornadas calculadas: por día para toda la empresa (con ámbito), por empleado y el detalle con su historial.
 */
class JornadaController extends Controller
{
    use AplicaAmbito;

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'estatus' => ['nullable', Rule::in(Jornada::ESTATUS)],
            'departamento_id' => ['nullable', 'integer'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        // Por omisión, ayer: el último día ya cerrado.
        $ayer = CarbonImmutable::now($empresa->zona_horaria)->subDay()->toDateString();
        $desde = $datos['desde'] ?? $ayer;
        $hasta = $datos['hasta'] ?? ($datos['desde'] ?? $ayer);

        $consulta = $empresa->jornadas()->vigentes()
            ->whereBetween('fecha', [$desde, $hasta])
            ->whereIn('empleado_id', $this->empleadosVisibles($request, $empresa, $datos['departamento_id'] ?? null))
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id));

        $resumen = (clone $consulta)->toBase()
            ->selectRaw('estatus, count(*) as total')
            ->groupBy('estatus')
            ->pluck('total', 'estatus');

        $jornadas = $consulta
            ->when($datos['estatus'] ?? null, fn ($q, $estatus) => $q->where('estatus', $estatus))
            ->with('empresa', 'empleado', 'turno')
            ->orderByDesc('fecha')
            ->orderBy(Empleado::select('numero_empleado')->whereColumn('empleados.id', 'jornadas.empleado_id'))
            ->paginate(50);

        return JornadaResource::collection($jornadas)->additional(['meta' => [
            'desde' => $desde,
            'hasta' => $hasta,
            'resumen' => $resumen,
        ]]);
    }

    /** Días de un empleado, con tramos e incidencias (por omisión las últimas dos semanas). */
    public function empleado(Request $request, Empresa $empresa, Empleado $empleado): AnonymousResourceCollection
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $datos = $request->validate(['desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde']]);

        $hasta = $datos['hasta'] ?? CarbonImmutable::now($empresa->zona_horaria)->toDateString();
        $desde = $datos['desde'] ?? CarbonImmutable::parse($hasta)->subDays(13)->toDateString();

        return JornadaResource::collection(
            $empleado->jornadas()->vigentes()
                ->whereBetween('fecha', [$desde, $hasta])
                ->with('empresa', 'turno', 'intervalos', 'incidencias.empresa', 'incidencias.resolutor')
                ->orderByDesc('fecha')
                ->get(),
        );
    }

    /** Detalle de un día con todas sus versiones (recálculos). */
    public function show(Request $request, Empresa $empresa, Jornada $jornada): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $jornada->empleado);

        $versiones = Jornada::where('empleado_id', $jornada->empleado_id)
            ->whereDate('fecha', $jornada->fecha)
            ->with('empresa', 'turno', 'intervalos', 'ejecucion.ejecutor')
            ->orderByDesc('id')
            ->get();

        $jornada->load('empresa', 'empleado', 'turno', 'intervalos', 'incidencias.empresa', 'incidencias.resolutor', 'ejecucion.ejecutor');

        return response()->json(['data' => [
            ...JornadaResource::make($jornada)->resolve($request),
            'versiones' => JornadaResource::collection($versiones)->resolve($request),
        ]]);
    }

    /** Subconsulta de ids de empleados visibles para el usuario (ámbito) y, si se pide, de un departamento. */
    private function empleadosVisibles(Request $request, Empresa $empresa, ?int $departamentoId)
    {
        return $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)
            ->when($departamentoId, fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->select('id');
    }
}
