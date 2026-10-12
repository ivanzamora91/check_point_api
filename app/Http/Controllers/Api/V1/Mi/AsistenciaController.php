<?php

namespace App\Http\Controllers\Api\V1\Mi;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mi\SolicitudChecada;
use App\Http\Resources\EventoAsistenciaResource;
use App\Models\Empleado;
use App\Servicios\ServicioEventoAsistencia;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Asistencia del propio empleado (app móvil): estado de hoy, checar, sincronizar lo guardado sin conexión e historial.
 */
class AsistenciaController extends Controller
{
    public function __construct(private readonly ServicioEventoAsistencia $eventos) {}

    public function estado(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request, 'asistencia.checar');
        $estado = $this->eventos->estado($empleado);
        $politica = $estado['politica'];
        $zona = $empleado->empresa->zona_horaria;

        return response()->json(['data' => [
            'estado' => $estado['estado'],
            'siguientes' => $estado['siguientes'],
            'hora_servidor' => CarbonImmutable::now($zona)->toIso8601String(),
            'jornada' => $estado['jornada']->toArray(),
            'politica' => [
                'metodos' => $politica->metodos(),
                'permite_fuera_linea' => $politica->reglas['permite_fuera_linea'],
                'restringe_ubicacion' => $politica->reglas['restringe_ubicacion'],
                'precision_maxima_metro' => $politica->reglas['precision_maxima_metro'],
                'modalidad_comida' => $politica->reglas['modalidad_comida'],
                'requiere_prueba_vida' => $politica->reglas['requiere_prueba_vida'],
                'ubicaciones' => $politica->ubicaciones->map->only(['id', 'nombre', 'latitud', 'longitud', 'radio_metro'])->values(),
            ],
            'eventos' => EventoAsistenciaResource::collection($estado['eventos']->load('empresa', 'ubicacion')),
            'perfil_facial' => $empleado->perfilFacial()->exists(),
        ]]);
    }

    /** Checada en línea. Si no cumple la política responde 422 con el motivo y no se guarda. */
    public function checar(SolicitudChecada $request): JsonResponse
    {
        $empleado = $this->empleado($request, 'asistencia.checar');
        $datos = $request->validated();

        $evento = str_starts_with($datos['metodo'], 'facial')
            ? $this->eventos->registrarConRostro(
                $empleado,
                [...Arr::except($datos, 'fotos'), 'es_fuera_linea' => false],
                array_map(fn (UploadedFile $f) => $f->get(), $request->file('fotos', [])),
            )
            : $this->eventos->registrar($empleado, $datos);

        return EventoAsistenciaResource::make($evento->load('empresa', 'ubicacion'))
            ->response()
            ->setStatusCode($evento->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Checadas guardadas sin conexión, en el orden en que ocurrieron. Cada una se resuelve por separado:
     * aceptada, pendiente de revisión o rechazada. Reenviar el mismo lote no duplica nada.
     */
    public function sincronizar(SolicitudChecada $request): JsonResponse
    {
        $empleado = $this->empleado($request, 'asistencia.checar');

        $resultados = collect($request->validated('checadas'))
            ->sortBy(fn ($c) => Carbon::parse($c['fecha_hora_dispositivo'])->getTimestamp())
            ->map(function (array $checada) use ($empleado) {
                try {
                    $evento = $this->eventos->registrar($empleado, $checada);

                    return [
                        'clave_idempotencia' => $checada['clave_idempotencia'],
                        'estatus' => $evento->estatus,
                        'evento' => EventoAsistenciaResource::make($evento->load('empresa', 'ubicacion')),
                    ];
                } catch (ErrorNegocio $error) {
                    return [
                        'clave_idempotencia' => $checada['clave_idempotencia'],
                        'estatus' => 'error',
                        'codigo' => $error->codigo,
                        'mensaje' => $error->getMessage(),
                    ];
                }
            })
            ->values();

        return response()->json(['data' => $resultados]);
    }

    public function historial(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request, 'asistencia.propia');
        $zona = $empleado->empresa->zona_horaria;
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);

        $hasta = CarbonImmutable::parse($datos['hasta'] ?? CarbonImmutable::now($zona)->toDateString(), $zona)->endOfDay();
        $desde = CarbonImmutable::parse($datos['desde'] ?? $hasta->subDays(13)->toDateString(), $zona)->startOfDay();
        $desde = $desde->max($hasta->subDays(62)->startOfDay());

        $eventos = $empleado->eventosAsistencia()
            ->whereBetween('fecha_hora_evento', [$desde->utc(), $hasta->utc()])
            ->with('empresa', 'ubicacion')
            ->orderByDesc('fecha_hora_evento')
            ->get();

        return response()->json(['data' => EventoAsistenciaResource::collection($eventos)]);
    }

    private function empleado(Request $request, string $permiso): Empleado
    {
        $usuario = $request->user();
        $empleado = $usuario->empleado;

        if (! $empleado || ! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('SIN_EMPLEADO', 'Su usuario no corresponde a un empleado activo.', 403);
        }

        abort_unless($usuario->tienePermiso($permiso, $empleado->empresa_id), 403);

        return $empleado;
    }
}
