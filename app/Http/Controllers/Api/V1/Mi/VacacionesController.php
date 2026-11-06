<?php

namespace App\Http\Controllers\Api\V1\Mi;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Resources\SolicitudVacacionesResource;
use App\Models\AprobacionPermiso;
use App\Models\Empleado;
use App\Models\PermisoLaboral;
use App\Models\PoliticaVacaciones;
use App\Servicios\ServicioVacaciones;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Vacaciones del propio empleado (saldo, solicitar, retirar) y de su equipo cuando es jefe directo
 * (bandeja de aprobación y calendario de quién está fuera). El jefe aprueba por la relación, sin permiso extra.
 */
class VacacionesController extends Controller
{
    public function __construct(private readonly ServicioVacaciones $vacaciones) {}

    public function index(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $politica = $this->vacaciones->politica($empleado->empresa);
        if (! $politica->activo) {
            return response()->json(['data' => ['activo' => false]]);
        }

        $this->vacaciones->generarPeriodos($empleado, $politica);
        $solicitudes = $this->consulta($empleado->permisosLaborales())->latest('fecha_inicio')->limit(30)->get();

        return response()->json(['data' => [
            'activo' => true,
            'dias_anticipacion' => $politica->dia_anticipacion,
            // Primer día que se puede pedir (hoy + anticipación, en la zona de la empresa).
            'fecha_minima' => CarbonImmutable::now($empleado->empresa->zona_horaria)->addDays($politica->dia_anticipacion)->toDateString(),
            'dias_maximo_solicitud' => $politica->dia_maximo_solicitud,
            'saldo' => $this->vacaciones->saldo($empleado),
            'solicitudes' => SolicitudVacacionesResource::collection($solicitudes),
            'es_jefe' => $this->subordinados($request)->exists(),
        ]]);
    }

    /** Días hábiles del rango y cómo queda el saldo, antes de enviar. */
    public function dias(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $datos = $request->validate([
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
        ]);

        $dias = $this->vacaciones->diasHabiles($empleado, $datos['fecha_inicio'], $datos['fecha_fin']);
        $disponible = $this->vacaciones->saldo($empleado)['disponible'];

        return response()->json(['data' => ['dias' => $dias, 'disponible' => $disponible, 'restante' => round($disponible - $dias, 2)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $datos = $request->validate([
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);

        $permiso = $this->vacaciones->solicitar($empleado, $datos['fecha_inicio'], $datos['fecha_fin'], $datos['motivo'] ?? null, $request->user());

        return SolicitudVacacionesResource::make($this->consulta(PermisoLaboral::query())->findOrFail($permiso->id))->response()->setStatusCode(201);
    }

    public function retirar(Request $request, PermisoLaboral $permiso): JsonResponse
    {
        $empleado = $this->empleado($request);
        abort_unless($permiso->empleado_id === $empleado->id && $this->vacaciones->esVacaciones($permiso), 404);

        $this->vacaciones->retirar($permiso);

        return SolicitudVacacionesResource::make($this->consulta(PermisoLaboral::query())->findOrFail($permiso->id))->response();
    }

    /** Jefe directo: solicitudes de su equipo que le toca aprobar y calendario de los próximos 60 días. */
    public function equipo(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $porAprobar = $this->consulta(PermisoLaboral::query())
            ->where('estatus', PermisoLaboral::PENDIENTE)
            ->whereHas('aprobaciones', fn ($q) => $q->where('aprobador_id', $usuario->id)
                ->where('tipo', PoliticaVacaciones::JEFE_DIRECTO)
                ->where('estatus', AprobacionPermiso::PENDIENTE)
                ->whereColumn('aprobaciones_permisos.paso', 'permisos_laborales.paso_actual'))
            ->orderBy('fecha_inicio')
            ->get()
            ->each(fn (PermisoLaboral $p) => $p->setAttribute('puede_resolver', true));

        $hoy = CarbonImmutable::now();
        $calendario = $this->consulta(PermisoLaboral::query())
            ->whereIn('empleado_id', $this->subordinados($request)->select('empleados.id'))
            ->whereIn('estatus', [PermisoLaboral::PENDIENTE, PermisoLaboral::AUTORIZADO])
            ->whereDate('fecha_fin', '>=', $hoy->toDateString())
            ->whereDate('fecha_inicio', '<=', $hoy->addDays(60)->toDateString())
            ->orderBy('fecha_inicio')
            ->get();

        return response()->json(['data' => [
            'por_aprobar' => SolicitudVacacionesResource::collection($porAprobar),
            'calendario' => SolicitudVacacionesResource::collection($calendario),
        ]]);
    }

    public function aprobar(Request $request, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarJefe($request, $permiso);
        $datos = $request->validate(['comentario' => ['nullable', 'string', 'max:255']]);
        $this->vacaciones->aprobar($permiso, $request->user(), $datos['comentario'] ?? null);

        return SolicitudVacacionesResource::make($this->consulta(PermisoLaboral::query())->findOrFail($permiso->id))->response();
    }

    public function rechazar(Request $request, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarJefe($request, $permiso);
        $datos = $request->validate(['comentario' => ['required', 'string', 'max:255']]);
        $this->vacaciones->rechazar($permiso, $request->user(), $datos['comentario']);

        return SolicitudVacacionesResource::make($this->consulta(PermisoLaboral::query())->findOrFail($permiso->id))->response();
    }

    /** 404 si no es una solicitud donde este usuario es el jefe directo (no se revela que existe). */
    private function asegurarJefe(Request $request, PermisoLaboral $permiso): void
    {
        $esSuya = $permiso->aprobaciones()->where('aprobador_id', $request->user()->id)->where('tipo', PoliticaVacaciones::JEFE_DIRECTO)->exists();
        abort_unless($esSuya, 404);
    }

    /** Mi equipo: quien me tiene de jefe en su asignación o, sin jefe propio, está en un departamento que dirijo. */
    private function subordinados(Request $request)
    {
        $yo = $request->user()->empleado?->id ?? 0;

        return Empleado::query()->enAlta()->whereKeyNot($yo)
            ->whereHas('asignacionVigente', fn ($q) => $q->where(fn ($w) => $w->where('jefe_empleado_id', $yo)
                ->orWhere(fn ($o) => $o->whereNull('jefe_empleado_id')
                    ->whereHas('departamento', fn ($d) => $d->where('jefe_empleado_id', $yo)))));
    }

    private function consulta($consulta)
    {
        return $consulta->whereHas('tipo', fn ($q) => $q->where('clave', 'VAC'))
            ->with('empresa', 'tipo', 'solicitante', 'empleado.asignacionVigente.departamento', 'aprobaciones.aprobador', 'aprobaciones.resolutor');
    }

    private function empleado(Request $request): Empleado
    {
        $empleado = $request->user()->empleado;

        if (! $empleado || ! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('SIN_EMPLEADO', 'Su usuario no corresponde a un empleado activo.', 403);
        }

        return $empleado;
    }
}
