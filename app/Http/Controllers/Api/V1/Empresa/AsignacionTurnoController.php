<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudAsignacionTurno;
use App\Http\Resources\AsignacionTurnoResource;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Servicios\ServicioCalendarioTurno;
use App\Servicios\ServicioTurnos;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class AsignacionTurnoController extends Controller
{
    use AplicaAmbito;

    private const CAMPOS = ['turno_id', 'rotacion_id', 'posicion_inicial', 'fecha_inicio', 'motivo'];

    public function __construct(private readonly ServicioTurnos $turnos) {}

    /** Historial de turnos del empleado (el más reciente primero). */
    public function index(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $asignaciones = $empleado->asignacionesTurno()->with('turno', 'rotacion')->latest('fecha_inicio')->latest('id')->get();

        return response()->json(['data' => AsignacionTurnoResource::collection($asignaciones)]);
    }

    public function store(SolicitudAsignacionTurno $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $asignacion = $this->turnos->asignar($empleado, Arr::only($request->validated(), self::CAMPOS), $request->user());

        return AsignacionTurnoResource::make($asignacion->load('turno', 'rotacion'))->response()->setStatusCode(201);
    }

    /** El mismo turno o rotación a varios empleados (por lista o por departamento), dentro del ámbito. */
    public function masiva(SolicitudAsignacionTurno $request, Empresa $empresa): JsonResponse
    {
        $empleados = $empresa->empleados()->getQuery()
            ->when($request->input('empleado_ids'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($request->input('departamento_id'), fn ($q, $id) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)));

        $total = $this->turnos->asignarMasivo(
            $this->filtrarPorAmbito($empleados, $request, $empresa),
            Arr::only($request->validated(), self::CAMPOS),
            $request->user(),
        );

        return response()->json(['asignados' => $total]);
    }

    /** Qué le toca al empleado cada día del rango (máximo 62 días). */
    public function calendario(Request $request, Empresa $empresa, Empleado $empleado, ServicioCalendarioTurno $calendario): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);

        $desde = CarbonImmutable::parse($datos['desde'] ?? $hoy->toDateString());
        $hasta = CarbonImmutable::parse($datos['hasta'] ?? $desde->addDays(13)->toDateString());

        if ($desde->diffInDays($hasta) > 62) {
            $hasta = $desde->addDays(62);
        }

        $jornadas = $calendario->calendario($empleado, $desde->toDateString(), $hasta->toDateString());

        return response()->json(['data' => array_map(fn ($j) => $j->toArray(), $jornadas)]);
    }
}
