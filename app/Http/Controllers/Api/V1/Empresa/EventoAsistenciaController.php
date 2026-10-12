<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudEventoManual;
use App\Http\Resources\EventoAsistenciaDetalleResource;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Servicios\ServicioEventoAsistencia;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Checadas de la empresa: consulta por ámbito, revisión de pendientes, anulación y captura manual.
 */
class EventoAsistenciaController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioEventoAsistencia $eventos) {}

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'estatus' => ['nullable', Rule::in([...EventoAsistencia::VALIDOS, EventoAsistencia::RECHAZADO, EventoAsistencia::ANULADO])],
            'empleado_id' => ['nullable', 'integer'],
            'departamento_id' => ['nullable', 'integer'],
        ]);

        $zona = $empresa->zona_horaria;
        $hasta = CarbonImmutable::parse($datos['hasta'] ?? CarbonImmutable::now($zona)->toDateString(), $zona)->endOfDay();
        $desde = CarbonImmutable::parse($datos['desde'] ?? $hasta->subDays(6)->toDateString(), $zona)->startOfDay();

        $empleados = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)
            ->when($datos['departamento_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->select('id');

        $consulta = $empresa->eventosAsistencia()
            ->whereIn('empleado_id', $empleados)
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id));

        // Las pendientes se cuentan sin importar el rango de fechas: son trabajo por hacer.
        $pendientes = (clone $consulta)->where('estatus', EventoAsistencia::PENDIENTE)->count();

        $eventos = $consulta
            ->when($datos['estatus'] ?? null, fn ($q, $estatus) => $q->where('estatus', $estatus))
            ->when(($datos['estatus'] ?? null) !== EventoAsistencia::PENDIENTE, fn ($q) => $q
                ->whereBetween('fecha_hora_evento', [$desde->utc(), $hasta->utc()]))
            ->with('empresa', 'empleado', 'ubicacion', 'creador', 'revisor')
            ->orderByDesc('fecha_hora_evento')
            ->orderByDesc('id')
            ->paginate(50);

        return EventoAsistenciaDetalleResource::collection($eventos)->additional(['meta' => [
            'pendientes' => $pendientes,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
        ]]);
    }

    public function store(SolicitudEventoManual $request, Empresa $empresa): JsonResponse
    {
        $empleado = $empresa->empleados()->findOrFail($request->integer('empleado_id'));
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $evento = $this->eventos->registrarManual($empresa, $empleado, $request->validated(), $request->user());

        return $this->respuesta($evento, 201);
    }

    public function revisar(Request $request, Empresa $empresa, EventoAsistencia $evento): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $evento->empleado);
        $datos = $request->validate([
            'decision' => ['required', Rule::in(['aceptar', 'rechazar'])],
            'comentario' => ['nullable', 'required_if:decision,rechazar', 'string', 'max:255'],
        ], attributes: ['decision' => 'decisión']);

        $this->eventos->revisar($evento, $datos['decision'] === 'aceptar', $datos['comentario'] ?? null, $request->user());

        return $this->respuesta($evento);
    }

    public function anular(Request $request, Empresa $empresa, EventoAsistencia $evento): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $evento->empleado);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:255']]);

        $this->eventos->anular($evento, $datos['motivo'], $request->user());

        return $this->respuesta($evento);
    }

    private function respuesta(EventoAsistencia $evento, int $estado = 200): JsonResponse
    {
        return EventoAsistenciaDetalleResource::make($evento->load('empresa', 'empleado', 'ubicacion', 'creador', 'revisor'))
            ->response()
            ->setStatusCode($estado);
    }
}
