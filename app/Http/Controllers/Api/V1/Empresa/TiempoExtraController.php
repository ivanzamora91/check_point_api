<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Resources\JornadaResource;
use App\Http\Resources\SolicitudTiempoExtraResource;
use App\Models\Empresa;
use App\Models\SolicitudTiempoExtra;
use App\Servicios\ServicioTiempoExtra;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Tiempo extra: días con extra sin solicitar, solicitudes y su autorización (por ámbito). */
class TiempoExtraController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioTiempoExtra $tiempoExtra) {}

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'estatus' => ['nullable', Rule::in([...SolicitudTiempoExtra::ACTIVAS, SolicitudTiempoExtra::RECHAZADA, SolicitudTiempoExtra::CANCELADA, 'todas'])],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'departamento_id' => ['nullable', 'integer'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        $estatus = $datos['estatus'] ?? SolicitudTiempoExtra::PENDIENTE;
        $desde = $datos['desde'] ?? $hoy->subDays(30)->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->toDateString();

        $consulta = $empresa->solicitudesTiempoExtra()
            ->whereIn('empleado_id', $this->empleados($request, $empresa, $datos['departamento_id'] ?? null))
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id));

        $pendientes = (clone $consulta)->where('estatus', SolicitudTiempoExtra::PENDIENTE)->count();

        $solicitudes = $consulta
            ->when($estatus !== 'todas', fn ($q) => $q->where('estatus', $estatus))
            // Las pendientes se ven todas; el resto, en el rango de fechas.
            ->when($estatus !== SolicitudTiempoExtra::PENDIENTE, fn ($q) => $q->whereBetween('fecha', [$desde, $hasta]))
            ->with('empresa', 'empleado', 'jornada', 'solicitante', 'revisor')
            ->orderByDesc('fecha')
            ->paginate(50);

        return SolicitudTiempoExtraResource::collection($solicitudes)->additional(['meta' => [
            'pendientes' => $pendientes,
            'desde' => $desde,
            'hasta' => $hasta,
        ]]);
    }

    /** Días de los últimos 30 con extra calculado que nadie ha solicitado. */
    public function candidatas(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate(['departamento_id' => ['nullable', 'integer'], 'empleado_id' => ['nullable', 'integer']]);
        $desde = CarbonImmutable::now($empresa->zona_horaria)->subDays(ServicioTiempoExtra::DIAS_PARA_SOLICITAR)->toDateString();

        $jornadas = $empresa->jornadas()->vigentes()
            ->where('minuto_extra_calculado', '>', 0)
            ->whereDate('fecha', '>=', $desde)
            ->whereIn('empleado_id', $this->empleados($request, $empresa, $datos['departamento_id'] ?? null))
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('solicitudes_tiempo_extra')
                ->whereColumn('solicitudes_tiempo_extra.empleado_id', 'jornadas.empleado_id')
                ->whereColumn('solicitudes_tiempo_extra.fecha', 'jornadas.fecha')
                ->whereIn('solicitudes_tiempo_extra.estatus', SolicitudTiempoExtra::ACTIVAS))
            ->with('empresa', 'empleado', 'turno')
            ->orderByDesc('fecha')
            ->limit(200)
            ->get();

        return JornadaResource::collection($jornadas);
    }

    /**
     * Bandeja del autorizador: días con extra calculado que nadie ha autorizado ni rechazado, con la
     * justificación del empleado o su supervisor si la hay. Por omisión, los últimos 30 días.
     */
    public function porAutorizar(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'departamento_id' => ['nullable', 'integer'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        $desde = $datos['desde'] ?? $hoy->subDays(ServicioTiempoExtra::DIAS_PARA_SOLICITAR)->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->toDateString();

        $jornadas = $empresa->jornadas()->vigentes()
            ->where('minuto_extra_calculado', '>', 0)
            // Sin decisión, o justificado otra vez después de un rechazo.
            ->where(fn ($q) => $q->whereNull('minuto_extra_autorizado')->orWhereExists(fn ($s) => $s->selectRaw('1')
                ->from('solicitudes_tiempo_extra')
                ->whereColumn('solicitudes_tiempo_extra.empleado_id', 'jornadas.empleado_id')
                ->whereColumn('solicitudes_tiempo_extra.fecha', 'jornadas.fecha')
                ->where('solicitudes_tiempo_extra.estatus', SolicitudTiempoExtra::PENDIENTE)))
            ->whereBetween('fecha', [$desde, $hasta])
            ->whereIn('empleado_id', $this->empleados($request, $empresa, $datos['departamento_id'] ?? null))
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id))
            ->with('empleado.asignacionVigente.departamento:id,nombre')
            ->orderBy('fecha')
            ->limit(500)
            ->get();

        $justificaciones = SolicitudTiempoExtra::query()
            ->where('empresa_id', $empresa->id)
            ->where('estatus', SolicitudTiempoExtra::PENDIENTE)
            ->whereIn('empleado_id', $jornadas->pluck('empleado_id')->unique())
            ->whereBetween('fecha', [$desde, $hasta])
            ->with('solicitante:id,nombre')
            ->get()
            ->keyBy(fn (SolicitudTiempoExtra $s) => $s->empleado_id.'|'.$s->fecha->toDateString());

        $zona = $empresa->zona_horaria;
        $hora = fn (?CarbonImmutable $m) => $m?->setTimezone($zona)->format('H:i');

        return response()->json([
            'data' => $jornadas->map(function ($j) use ($justificaciones, $hora) {
                $s = $justificaciones->get($j->empleado_id.'|'.$j->fecha->toDateString());

                return [
                    'jornada_id' => $j->id,
                    'fecha' => $j->fecha->toDateString(),
                    'tipo_dia' => $j->tipo_dia,
                    'empleado' => [
                        'id' => $j->empleado->id,
                        'numero_empleado' => $j->empleado->numero_empleado,
                        'nombre' => $j->empleado->nombreCompleto(),
                        'departamento' => $j->empleado->asignacionVigente?->departamento?->nombre,
                    ],
                    'entrada_programada' => $hora($j->entrada_programada),
                    'salida_programada' => $hora($j->salida_programada),
                    'entrada_real' => $hora($j->entrada_real),
                    'salida_real' => $hora($j->salida_real),
                    'minuto_extra_calculado' => $j->minuto_extra_calculado,
                    'justificacion' => $s ? [
                        'solicitud_id' => $s->id,
                        'motivo' => $s->motivo,
                        'minuto_solicitado' => $s->minuto_solicitado,
                        'solicitado_por' => $s->solicitante?->nombre,
                    ] : null,
                ];
            })->values(),
            'meta' => ['desde' => $desde, 'hasta' => $hasta, 'total' => $jornadas->count()],
        ]);
    }

    /**
     * Autoriza directo uno o varios días. Varios: aprobar todo lo calculado o rechazar (con comentario).
     * Parcial: un solo día, con los minutos y el comentario.
     */
    public function autorizar(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'jornada_ids' => ['required', 'array', 'min:1', 'max:500'],
            'jornada_ids.*' => ['integer', 'distinct'],
            'decision' => ['required', Rule::in(['aprobar', 'parcial', 'rechazar'])],
            'minuto_aprobado' => ['nullable', 'required_if:decision,parcial', 'integer', 'min:1'],
            'comentario' => ['nullable', 'required_unless:decision,aprobar', 'string', 'max:255'],
        ], attributes: ['jornada_ids' => 'días', 'decision' => 'decisión', 'minuto_aprobado' => 'minutos autorizados']);

        $jornadas = $empresa->jornadas()->whereIn('id', $datos['jornada_ids'])
            ->whereIn('empleado_id', $this->empleados($request, $empresa, null))
            ->with('empleado', 'empresa')
            ->get();
        abort_if($jornadas->count() !== count($datos['jornada_ids']), 404);

        if ($datos['decision'] === 'parcial') {
            if ($jornadas->count() !== 1) {
                throw new ErrorNegocio('PARCIAL_UN_DIA', 'La autorización parcial es de un día a la vez.', 422);
            }
            $this->tiempoExtra->autorizarJornada($jornadas->first(), 'parcial', $datos['minuto_aprobado'], $datos['comentario'], $request->user());

            return response()->json(['data' => ['procesadas' => 1, 'errores' => []]]);
        }

        $resultado = $this->tiempoExtra->autorizarLote($jornadas, $datos['decision'], $datos['comentario'] ?? null, $request->user());

        // Uno solo que falló: se responde como error.
        if ($jornadas->count() === 1 && $resultado['errores'] !== []) {
            throw new ErrorNegocio('AUTORIZACION_RECHAZADA', $resultado['errores'][0]['mensaje'], 422);
        }

        return response()->json(['data' => $resultado]);
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'jornada_id' => ['required', 'integer', Rule::exists('jornadas', 'id')->where('empresa_id', $empresa->id)],
            'minuto_solicitado' => ['required', 'integer', 'min:1', 'max:1440'],
            'motivo' => ['required', 'string', 'max:255'],
        ], attributes: ['minuto_solicitado' => 'minutos', 'jornada_id' => 'jornada']);

        $jornada = $empresa->jornadas()->findOrFail($datos['jornada_id']);
        $this->asegurarEnAmbito($request, $empresa, $jornada->empleado);

        $solicitud = $this->tiempoExtra->solicitar($jornada, $datos['minuto_solicitado'], $datos['motivo'], $request->user());

        return $this->respuesta($solicitud, 201);
    }

    public function revisar(Request $request, Empresa $empresa, SolicitudTiempoExtra $solicitud): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $solicitud->empleado);
        $datos = $request->validate([
            'decision' => ['required', Rule::in(['aprobar', 'parcial', 'rechazar'])],
            'minuto_aprobado' => ['nullable', 'required_if:decision,parcial', 'integer', 'min:1'],
            'comentario' => ['nullable', 'required_unless:decision,aprobar', 'string', 'max:255'],
        ], attributes: ['decision' => 'decisión', 'minuto_aprobado' => 'minutos aprobados']);

        $this->tiempoExtra->revisar($solicitud, $datos['decision'], $datos['minuto_aprobado'] ?? null, $datos['comentario'] ?? null, $request->user());

        return $this->respuesta($solicitud);
    }

    public function cancelar(Request $request, Empresa $empresa, SolicitudTiempoExtra $solicitud): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $solicitud->empleado);

        $this->tiempoExtra->cancelar($solicitud, $request->user());

        return $this->respuesta($solicitud);
    }

    private function empleados(Request $request, Empresa $empresa, ?int $departamentoId): Builder
    {
        return $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)
            ->when($departamentoId, fn ($q, $id) => $q->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->select('id');
    }

    private function respuesta(SolicitudTiempoExtra $solicitud, int $estado = 200): JsonResponse
    {
        return SolicitudTiempoExtraResource::make($solicitud->load('empresa', 'empleado', 'jornada', 'solicitante', 'revisor'))
            ->response()
            ->setStatusCode($estado);
    }
}
