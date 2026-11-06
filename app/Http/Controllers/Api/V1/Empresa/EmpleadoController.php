<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudEmpleado;
use App\Http\Resources\EmpleadoResource;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Servicios\ServicioEmpleados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class EmpleadoController extends Controller
{
    use AplicaAmbito;

    private const CAMPOS_ASIGNACION = ['division_id', 'departamento_id', 'puesto_id', 'jefe_empleado_id'];

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estatus' => ['nullable', 'in:alta,baja,todos'],
            'departamento_id' => ['nullable', 'integer'],
            'puesto_id' => ['nullable', 'integer'],
        ]);

        $estatus = $request->input('estatus', Empleado::ALTA);

        $consulta = $empresa->empleados()->getQuery()
            ->with([
                'asignacionVigente.departamento', 'asignacionVigente.puesto', 'asignacionVigente.division', 'usuario',
                'asignacionTurnoVigente.turno', 'asignacionTurnoVigente.rotacion',
            ])
            ->when($estatus !== 'todos', fn ($q) => $q->where('estatus', $estatus))
            ->when($request->input('buscar'), fn ($q, $texto) => $q->where(fn ($q) => $q
                ->where('numero_empleado', 'like', "{$texto}%")
                ->orWhere('curp', 'like', "{$texto}%")
                ->orWhereRaw("CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) LIKE ?", ["%{$texto}%"])))
            ->when($request->input('departamento_id'), fn ($q, $id) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $id)))
            ->when($request->input('puesto_id'), fn ($q, $id) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('puesto_id', $id)))
            ->orderBy('apellido_paterno')
            ->orderBy('apellido_materno')
            ->orderBy('nombre');

        return EmpleadoResource::collection($this->filtrarPorAmbito($consulta, $request, $empresa)->paginate(25));
    }

    public function store(SolicitudEmpleado $request, Empresa $empresa, ServicioEmpleados $servicio): JsonResponse
    {
        $this->asegurarDepartamentoEnAmbito($request, $empresa, $request->integer('departamento_id') ?: null);

        $datos = $request->validated();
        $empleado = $servicio->alta(
            $empresa,
            Arr::except($datos, self::CAMPOS_ASIGNACION),
            Arr::only($datos, self::CAMPOS_ASIGNACION),
            $request->user(),
        );

        return EmpleadoResource::make($empleado->load('asignacionVigente.departamento', 'asignacionVigente.puesto'))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Lista ligera de empleados en alta (para elegir jefe): número, nombre y si tiene usuario para aprobar.
     * De toda la empresa, porque un jefe puede estar en otra área.
     */
    public function opciones(Empresa $empresa): JsonResponse
    {
        $empleados = $empresa->empleados()->enAlta()->with('usuario:id,activo')
            ->orderBy('apellido_paterno')->orderBy('apellido_materno')->orderBy('nombre')
            ->limit(5000)
            ->get(['id', 'numero_empleado', 'nombre', 'apellido_paterno', 'apellido_materno', 'usuario_id']);

        return response()->json(['data' => $empleados->map(fn (Empleado $e) => [
            'id' => $e->id,
            'numero_empleado' => $e->numero_empleado,
            'nombre' => $e->nombreCompleto(),
            'tiene_usuario' => (bool) $e->usuario?->activo,
        ])->values()]);
    }

    public function show(Request $request, Empresa $empresa, Empleado $empleado): EmpleadoResource
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        return EmpleadoResource::make($empleado->load([
            'usuario',
            'asignacionVigente.division', 'asignacionVigente.departamento.jefe.usuario', 'asignacionVigente.puesto', 'asignacionVigente.jefe.usuario',
            'asignaciones' => fn ($q) => $q->with('division', 'departamento', 'puesto', 'jefe')->latest('fecha_inicio')->latest('id'),
            'movimientos' => fn ($q) => $q->with('usuario')->latest('fecha')->latest('id'),
        ]));
    }

    public function update(SolicitudEmpleado $request, Empresa $empresa, Empleado $empleado): EmpleadoResource
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $empleado->update($request->validated());

        return EmpleadoResource::make($empleado->load('asignacionVigente.departamento', 'asignacionVigente.puesto'));
    }
}
