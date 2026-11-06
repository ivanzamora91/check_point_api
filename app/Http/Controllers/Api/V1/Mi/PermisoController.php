<?php

namespace App\Http\Controllers\Api\V1\Mi;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Api\V1\Empresa\PermisoLaboralController;
use App\Http\Controllers\Controller;
use App\Http\Resources\PermisoLaboralResource;
use App\Models\Empleado;
use App\Models\PermisoLaboral;
use App\Servicios\ServicioPermisosLaborales;
use App\Servicios\ServicioVacaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Permisos del propio empleado: consultar, solicitar (quedan pendientes de autorización) y retirar lo pendiente. */
class PermisoController extends Controller
{
    public function __construct(
        private readonly ServicioPermisosLaborales $permisos,
        private readonly ServicioVacaciones $vacaciones,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);

        return response()->json([
            'data' => PermisoLaboralResource::collection(
                $empleado->permisosLaborales()->with('empresa', 'tipo', 'autorizador')->latest('fecha_inicio')->limit(50)->get(),
            ),
            // Con el módulo de vacaciones activo, las vacaciones se piden en su propia pantalla.
            'tipos' => $this->permisos->tipos($empleado->empresa)->where('activo', true)
                ->reject(fn ($t) => $t->clave === 'VAC' && $this->vacaciones->activa($empleado->empresa))
                ->map->only(['id', 'nombre', 'es_con_goce'])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $datos = $request->validate(PermisoLaboralController::reglas($empleado->empresa), attributes: PermisoLaboralController::atributos());

        $this->vacaciones->asegurarFueraDelModulo($empleado->empresa, (int) $datos['tipo_permiso_id']);
        $permiso = $this->permisos->registrar($empleado, $datos, $request->user(), autorizado: false);

        return PermisoLaboralResource::make($permiso->load('empresa', 'tipo'))->response()->setStatusCode(201);
    }

    public function retirar(Request $request, PermisoLaboral $permiso): JsonResponse
    {
        $empleado = $this->empleado($request);
        abort_unless($permiso->empleado_id === $empleado->id, 404);

        $this->permisos->retirar($permiso);

        return PermisoLaboralResource::make($permiso->load('empresa', 'tipo'))->response();
    }

    private function empleado(Request $request): Empleado
    {
        $empleado = $request->user()->empleado;

        if (! $empleado || ! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('SIN_EMPLEADO', 'Su usuario no corresponde a un empleado activo.', 403);
        }

        abort_unless($request->user()->tienePermiso('permisos_laborales.solicitar', $empleado->empresa_id), 403);

        return $empleado;
    }
}
