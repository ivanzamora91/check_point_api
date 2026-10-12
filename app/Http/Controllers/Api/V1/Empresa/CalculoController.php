<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Resources\EjecucionCalculoResource;
use App\Jobs\CalcularAsistencia;
use App\Models\Empresa;
use App\Servicios\ServicioCalculoAsistencia;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Corridas del motor: historial y recálculo a petición (p. ej. tras cambiar un turno o una política). */
class CalculoController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioCalculoAsistencia $calculo) {}

    public function index(Empresa $empresa): AnonymousResourceCollection
    {
        return EjecucionCalculoResource::collection(
            $empresa->ejecucionesCalculo()->with('empresa', 'ejecutor')->latest('id')->limit(30)->get(),
        );
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();
        $datos = $request->validate([
            'desde' => ['required', 'date', 'before_or_equal:'.$hoy],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
            'departamento_id' => ['nullable', 'integer', Rule::exists('departamentos', 'id')->where('empresa_id', $empresa->id)],
            'empleado_ids' => ['nullable', 'array'],
            'empleado_ids.*' => ['integer', Rule::exists('empleados', 'id')->where('empresa_id', $empresa->id)],
            'motivo' => ['required', 'string', 'max:255'],
        ], attributes: ['desde' => 'fecha inicial', 'hasta' => 'fecha final']);

        if (CarbonImmutable::parse($datos['desde'])->diffInDays(CarbonImmutable::parse($datos['hasta'])) > 62) {
            return respuestaError('RANGO_EXCEDIDO', 'Se pueden recalcular hasta 63 días a la vez.', 422);
        }

        // Con ámbito, sólo sus empleados.
        $alcance = ['empleado_ids' => $datos['empleado_ids'] ?? null, 'departamento_id' => $datos['departamento_id'] ?? null];
        if ($request->user()->departamentosPermitidos($empresa->id) !== null) {
            $alcance['empleado_ids'] = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)
                ->when($alcance['empleado_ids'], fn ($q, $ids) => $q->whereIn('id', $ids))
                ->pluck('id')->all() ?: [0];
        }

        $ejecucion = $this->calculo->iniciar($empresa, $datos['desde'], $datos['hasta'], $alcance, $datos['motivo'], $request->user());

        if ($this->calculo->tamano($empresa, $datos['desde'], $ejecucion->fecha_hasta->toDateString(), $alcance) > ServicioCalculoAsistencia::LIMITE_SINCRONO) {
            CalcularAsistencia::dispatch($ejecucion->id);
            $estado = 202;
        } else {
            $this->calculo->procesar($ejecucion);
            $estado = 201;
        }

        return EjecucionCalculoResource::make($ejecucion->refresh()->load('empresa', 'ejecutor'))->response()->setStatusCode($estado);
    }
}
