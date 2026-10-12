<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudMovimientoEmpleado;
use App\Http\Resources\AsignacionResource;
use App\Http\Resources\EmpleadoResource;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Servicios\ServicioEmpleados;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

class MovimientoEmpleadoController extends Controller
{
    use AplicaAmbito;

    private const CAMPOS_ASIGNACION = ['division_id', 'departamento_id', 'puesto_id', 'jefe_empleado_id'];

    public function __construct(private readonly ServicioEmpleados $servicio) {}

    public function baja(SolicitudMovimientoEmpleado $request, Empresa $empresa, Empleado $empleado): EmpleadoResource
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        return EmpleadoResource::make($this->servicio->baja(
            $empleado,
            $request->validated('fecha'),
            $request->validated('motivo'),
            $request->user(),
        ));
    }

    public function reingreso(SolicitudMovimientoEmpleado $request, Empresa $empresa, Empleado $empleado): EmpleadoResource
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $asignacion = array_filter(Arr::only($request->validated(), self::CAMPOS_ASIGNACION));
        if (isset($asignacion['departamento_id'])) {
            $this->asegurarDepartamentoEnAmbito($request, $empresa, (int) $asignacion['departamento_id']);
        }

        $empleado = $this->servicio->reingreso(
            $empleado,
            $request->validated('fecha'),
            $request->validated('motivo'),
            $asignacion,
            $request->user(),
        );

        return EmpleadoResource::make($empleado->load('asignacionVigente.departamento', 'asignacionVigente.puesto'));
    }

    public function asignacion(SolicitudMovimientoEmpleado $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $this->asegurarDepartamentoEnAmbito($request, $empresa, $request->integer('departamento_id') ?: null);

        $asignacion = $this->servicio->cambiarAsignacion(
            $empleado,
            Arr::only($request->validated(), self::CAMPOS_ASIGNACION),
            $request->validated('fecha_inicio'),
            $request->validated('motivo'),
            $request->user(),
        );

        return AsignacionResource::make($asignacion->load('division', 'departamento', 'puesto', 'jefe'))
            ->response()
            ->setStatusCode(201);
    }
}
