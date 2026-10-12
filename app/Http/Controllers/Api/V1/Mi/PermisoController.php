<?php

namespace App\Http\Controllers\Api\V1\Mi;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Api\V1\Empresa\PermisoLaboralController;
use App\Http\Controllers\Controller;
use App\Http\Resources\PermisoLaboralResource;
use App\Models\Empleado;
use App\Servicios\ServicioPermisosLaborales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Permisos del propio empleado: consultar y solicitar (quedan pendientes de autorización). */
class PermisoController extends Controller
{
    public function __construct(private readonly ServicioPermisosLaborales $permisos) {}

    public function index(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);

        return response()->json([
            'data' => PermisoLaboralResource::collection(
                $empleado->permisosLaborales()->with('empresa', 'tipo', 'autorizador')->latest('fecha_inicio')->limit(50)->get(),
            ),
            'tipos' => $this->permisos->tipos($empleado->empresa)->where('activo', true)->map->only(['id', 'nombre', 'es_con_goce'])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $empleado = $this->empleado($request);
        $datos = $request->validate(PermisoLaboralController::reglas($empleado->empresa), attributes: PermisoLaboralController::atributos());

        $permiso = $this->permisos->registrar($empleado, $datos, $request->user(), autorizado: false);

        return PermisoLaboralResource::make($permiso->load('empresa', 'tipo'))->response()->setStatusCode(201);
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
