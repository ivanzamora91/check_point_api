<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudTurno;
use App\Http\Resources\TurnoResource;
use App\Models\Empresa;
use App\Models\ExcepcionCalendario;
use App\Models\PasoRotacion;
use App\Models\Turno;
use App\Servicios\ServicioTurnos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class TurnoController extends Controller
{
    public function __construct(private readonly ServicioTurnos $turnos) {}

    public function index(Empresa $empresa): AnonymousResourceCollection
    {
        return TurnoResource::collection(
            $empresa->turnos()->with('dias', 'pausas')->withCount('asignacionesVigentes')
                ->orderByDesc('activo')->orderBy('nombre')->get(),
        );
    }

    public function store(SolicitudTurno $request, Empresa $empresa): JsonResponse
    {
        $turno = $this->turnos->guardarTurno($empresa, null, $request->validated());

        return TurnoResource::make($turno->loadCount('asignacionesVigentes'))->response()->setStatusCode(201);
    }

    public function update(SolicitudTurno $request, Empresa $empresa, Turno $turno): TurnoResource
    {
        return TurnoResource::make($this->turnos->guardarTurno($empresa, $turno, $request->validated())->loadCount('asignacionesVigentes'));
    }

    /** Sólo si nadie lo usa ni lo usó; si no, se desactiva para conservar el historial. */
    public function destroy(Empresa $empresa, Turno $turno): Response
    {
        $usos = $turno->asignaciones()->count()
            + PasoRotacion::where('turno_id', $turno->id)->count()
            + ExcepcionCalendario::where('turno_id', $turno->id)->count();

        if ($usos > 0) {
            throw new ErrorNegocio(
                'TURNO_EN_USO',
                'No se puede eliminar el turno: está asignado a empleados, en una rotación o en el historial. Desactívelo en su lugar.',
                422,
            );
        }

        $turno->forceDelete();

        return response()->noContent();
    }
}
