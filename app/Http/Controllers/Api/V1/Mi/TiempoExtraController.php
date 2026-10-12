<?php

namespace App\Http\Controllers\Api\V1\Mi;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Resources\SolicitudTiempoExtraResource;
use App\Models\Empleado;
use App\Models\Jornada;
use App\Models\SolicitudTiempoExtra;
use App\Servicios\ServicioTiempoExtra;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tiempo extra del propio empleado: sus días con extra y sus solicitudes. */
class TiempoExtraController extends Controller
{
    public function __construct(private readonly ServicioTiempoExtra $tiempoExtra) {}

    public function index(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $zona = $empleado->empresa->zona_horaria;
        $desde = CarbonImmutable::now($zona)->subDays(ServicioTiempoExtra::DIAS_PARA_SOLICITAR)->toDateString();

        $solicitudes = $empleado->solicitudesTiempoExtra()
            ->whereDate('fecha', '>=', $desde)
            ->with('empresa', 'revisor')
            ->latest('id')
            ->get()
            // La más reciente de cada día (puede haber una cancelada o rechazada antes).
            ->unique(fn ($s) => $s->fecha->toDateString())
            ->keyBy(fn ($s) => $s->fecha->toDateString());

        $dias = $empleado->jornadas()->vigentes()
            ->where('minuto_extra_calculado', '>', 0)
            ->whereDate('fecha', '>=', $desde)
            ->orderByDesc('fecha')
            ->get()
            ->map(fn (Jornada $j) => [
                'jornada_id' => $j->id,
                'fecha' => $j->fecha->toDateString(),
                'entrada_real' => $j->entrada_real?->setTimezone($zona)->toIso8601String(),
                'salida_real' => $j->salida_real?->setTimezone($zona)->toIso8601String(),
                'minuto_extra_calculado' => $j->minuto_extra_calculado,
                'minuto_extra_autorizado' => $j->minuto_extra_autorizado,
                'solicitud' => ($s = $solicitudes->get($j->fecha->toDateString())) ? SolicitudTiempoExtraResource::make($s) : null,
            ]);

        return response()->json(['data' => $dias]);
    }

    public function store(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $datos = $request->validate([
            'jornada_id' => ['required', 'integer'],
            'minuto_solicitado' => ['required', 'integer', 'min:1', 'max:1440'],
            'motivo' => ['required', 'string', 'max:255'],
        ], attributes: ['minuto_solicitado' => 'minutos']);

        $jornada = $empleado->jornadas()->findOrFail($datos['jornada_id']);

        $solicitud = $this->tiempoExtra->solicitar($jornada, $datos['minuto_solicitado'], $datos['motivo'], $request->user());

        return SolicitudTiempoExtraResource::make($solicitud->load('empresa'))->response()->setStatusCode(201);
    }

    public function cancelar(Request $request, SolicitudTiempoExtra $solicitud): JsonResponse
    {
        $empleado = $this->empleado($request);
        abort_unless($solicitud->empleado_id === $empleado->id, 404);

        $this->tiempoExtra->cancelar($solicitud, $request->user());

        return SolicitudTiempoExtraResource::make($solicitud->load('empresa'))->response();
    }

    private function empleado(Request $request): Empleado
    {
        $empleado = $request->user()->empleado;

        if (! $empleado || ! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('SIN_EMPLEADO', 'Su usuario no corresponde a un empleado activo.', 403);
        }

        abort_unless($request->user()->tienePermiso('tiempo_extra.solicitar', $empleado->empresa_id), 403);

        return $empleado;
    }
}
