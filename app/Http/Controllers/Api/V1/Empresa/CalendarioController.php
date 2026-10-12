<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudCalendario;
use App\Models\DiaFestivo;
use App\Models\Empresa;
use App\Models\ExcepcionCalendario;
use App\Servicios\ServicioTurnos;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Días festivos y excepciones de calendario de la empresa.
 */
class CalendarioController extends Controller
{
    use AplicaAmbito;

    public function festivos(Request $request, Empresa $empresa): JsonResponse
    {
        $anio = (int) $request->input('anio', CarbonImmutable::now($empresa->zona_horaria)->year);

        $festivos = $empresa->festivos()->whereYear('fecha', $anio)->orderBy('fecha')->get();

        return response()->json(['data' => $festivos->map(fn ($f) => [
            'id' => $f->id,
            'fecha' => $f->fecha->toDateString(),
            'nombre' => $f->nombre,
            'es_obligatorio' => $f->es_obligatorio,
        ])]);
    }

    public function guardarFestivo(SolicitudCalendario $request, Empresa $empresa): JsonResponse
    {
        $festivo = $empresa->festivos()->create($request->validated());

        return response()->json(['data' => [
            'id' => $festivo->id,
            'fecha' => $festivo->fecha->toDateString(),
            'nombre' => $festivo->nombre,
            'es_obligatorio' => $festivo->es_obligatorio,
        ]], 201);
    }

    public function eliminarFestivo(Empresa $empresa, DiaFestivo $festivo): Response
    {
        $festivo->delete();

        return response()->noContent();
    }

    /** Agrega los días de descanso obligatorio de la LFT para el año indicado. */
    public function festivosOficiales(Request $request, Empresa $empresa, ServicioTurnos $turnos): JsonResponse
    {
        $datos = $request->validate(['anio' => ['required', 'integer', 'between:2020,2100']]);

        return response()->json(['agregados' => $turnos->cargarFestivosOficiales($empresa, (int) $datos['anio'])]);
    }

    public function excepciones(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate(['desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date']]);
        $desde = $datos['desde'] ?? CarbonImmutable::now($empresa->zona_horaria)->subMonth()->toDateString();
        $hasta = $datos['hasta'] ?? CarbonImmutable::parse($desde)->addMonths(4)->toDateString();
        $departamentos = $request->user()->departamentosPermitidos($empresa->id);

        $excepciones = $empresa->excepciones()
            ->whereBetween('fecha', [$desde, $hasta])
            // Con ámbito: sólo las de sus empleados y las de toda la empresa.
            ->when($departamentos !== null, fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('empleado_id')
                ->orWhereHas('empleado.asignacionVigente', fn ($a) => $a->whereIn('departamento_id', $departamentos))))
            ->with('empleado', 'turno')
            ->orderBy('fecha')
            ->get();

        return response()->json(['data' => $excepciones->map(fn (ExcepcionCalendario $e) => [
            'id' => $e->id,
            'fecha' => $e->fecha->toDateString(),
            'tipo' => $e->tipo,
            'motivo' => $e->motivo,
            'turno' => $e->turno?->only(['id', 'nombre']),
            'empleado' => $e->empleado ? [
                'id' => $e->empleado->id,
                'numero_empleado' => $e->empleado->numero_empleado,
                'nombre' => $e->empleado->nombreCompleto(),
            ] : null,
        ])]);
    }

    public function guardarExcepcion(SolicitudCalendario $request, Empresa $empresa): JsonResponse
    {
        if ($empleadoId = $request->integer('empleado_id')) {
            $this->asegurarEnAmbito($request, $empresa, $empresa->empleados()->findOrFail($empleadoId));
        } else {
            // Las excepciones de toda la empresa sólo las define quien administra turnos.
            abort_unless($request->user()->can('turnos.gestionar', $empresa), 403);
        }

        $excepcion = $empresa->excepciones()->create([
            ...$request->validated(),
            'registrado_por' => $request->user()->id,
        ]);

        return response()->json(['data' => ['id' => $excepcion->id]], 201);
    }

    public function eliminarExcepcion(Request $request, Empresa $empresa, ExcepcionCalendario $excepcion): Response
    {
        if ($excepcion->empleado) {
            $this->asegurarEnAmbito($request, $empresa, $excepcion->empleado);
        } else {
            abort_unless($request->user()->can('turnos.gestionar', $empresa), 403);
        }

        $excepcion->delete();

        return response()->noContent();
    }
}
