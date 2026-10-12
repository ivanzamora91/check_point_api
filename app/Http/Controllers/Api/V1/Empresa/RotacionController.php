<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudRotacion;
use App\Http\Resources\RotacionResource;
use App\Models\Empresa;
use App\Models\Rotacion;
use App\Servicios\ServicioTurnos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class RotacionController extends Controller
{
    public function __construct(private readonly ServicioTurnos $turnos) {}

    public function index(Empresa $empresa): AnonymousResourceCollection
    {
        return RotacionResource::collection(
            $empresa->rotaciones()->with('pasos.turno')->withCount('asignacionesVigentes')
                ->orderByDesc('activo')->orderBy('nombre')->get(),
        );
    }

    public function store(SolicitudRotacion $request, Empresa $empresa): JsonResponse
    {
        $rotacion = $this->turnos->guardarRotacion($empresa, null, $request->validated());

        return RotacionResource::make($rotacion->loadCount('asignacionesVigentes'))->response()->setStatusCode(201);
    }

    /** Cambiar los pasos afecta también a fechas pasadas de quienes la usan: sólo se permite si nadie la ha usado. */
    public function update(SolicitudRotacion $request, Empresa $empresa, Rotacion $rotacion): RotacionResource
    {
        if ($request->has('pasos') && $rotacion->asignaciones()->exists()) {
            throw new ErrorNegocio(
                'ROTACION_EN_USO',
                'Los pasos no se pueden cambiar porque la rotación ya se asignó (alteraría días pasados). Cree una rotación nueva.',
                422,
            );
        }

        return RotacionResource::make($this->turnos->guardarRotacion($empresa, $rotacion, $request->validated())->loadCount('asignacionesVigentes'));
    }

    public function destroy(Empresa $empresa, Rotacion $rotacion): Response
    {
        if ($rotacion->asignaciones()->exists()) {
            throw new ErrorNegocio('ROTACION_EN_USO', 'No se puede eliminar: la rotación ya se asignó a empleados. Desactívela en su lugar.', 422);
        }

        $rotacion->forceDelete();

        return response()->noContent();
    }
}
