<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Exportar a Microsip (plan, sección 13.3): el portal crea la orden y recibe un código de un solo uso
 * que pasa al agente de la PC. El agente descarga la orden de Kron y reporta el resultado aquí.
 */
class OrdenMicrosipController extends Controller
{
    public function index(Empresa $empresa): JsonResponse
    {
        $ordenes = $empresa->ordenesMicrosip()->with('solicitante', 'agente')->latest('id')->limit(50)->get();

        return response()->json(['data' => $ordenes->map(fn (OrdenMicrosip $o) => $this->datos($o))]);
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(OrdenMicrosip::TIPOS_NOMINA)],
            'nomina_id' => ['required', 'integer', 'min:1'],
            'simular' => ['sometimes', 'boolean'],
            'septimo_con_vacaciones' => ['sometimes', Rule::in(['completo', 'proporcional'])],
            'capturas_manuales' => ['sometimes', Rule::in(['error', 'omitir', 'reemplazar'])],
            'empleados' => ['required_if:tipo,exportar', 'array', 'max:5000'],
            'empleados.*.empleado_id' => ['required', 'integer', 'min:1', 'distinct'],
            'empleados.*.faltas' => ['nullable', 'array:dias,minutos'],
            'empleados.*.faltas.dias' => ['required_with:empleados.*.faltas', 'integer', 'between:0,7'],
            'empleados.*.faltas.minutos' => ['required_with:empleados.*.faltas', 'integer', 'between:0,599'],
            'empleados.*.horas_extra' => ['nullable', 'array:minutos,dias'],
            'empleados.*.horas_extra.minutos' => ['required_with:empleados.*.horas_extra', 'integer', 'between:0,5999'],
            'empleados.*.horas_extra.dias' => ['required_with:empleados.*.horas_extra', 'integer', 'between:0,7'],
            'empleados.*.vacaciones' => ['nullable', 'array'],
            'empleados.*.vacaciones.*.fecha_inicial' => ['required', 'date_format:Y-m-d'],
            'empleados.*.vacaciones.*.fecha_final' => ['required', 'date_format:Y-m-d', 'after_or_equal:empleados.*.vacaciones.*.fecha_inicial'],
            'empleados.*.vacaciones.*.dias' => ['required', 'integer', 'between:1,6'],
            'empleados.*.conceptos_desactivados' => ['nullable', 'array'],
            'empleados.*.conceptos_desactivados.*' => ['integer', 'min:1'],
        ]);

        // Lo que ejecutará el agente; la revisión de fondo (nómina abierta, saldos, conceptos) la hace él contra Microsip.
        $contenido = $datos['tipo'] === 'exportar'
            ? ['nomina_id' => $datos['nomina_id'], ...Arr::only($datos, ['simular', 'septimo_con_vacaciones', 'capturas_manuales', 'empleados'])]
            : ['nomina_id' => $datos['nomina_id']];

        [$orden, $codigo] = OrdenMicrosip::emitir($empresa, $datos['tipo'], $datos['nomina_id'], $contenido, $request->user());

        return response()->json(['data' => $this->datos($orden->load('solicitante')), 'codigo' => $codigo], 201);
    }

    /** Para que el portal confirme cómo terminó (el resultado lo reporta el agente directo a Kron). */
    public function show(Empresa $empresa, OrdenMicrosip $orden): JsonResponse
    {
        return response()->json(['data' => $this->datos($orden->load('solicitante', 'agente'), conResultado: true)]);
    }

    private function datos(OrdenMicrosip $orden, bool $conResultado = false): array
    {
        $zona = $orden->empresa->zona_horaria;
        $vencida = $orden->estatus === 'pendiente' && $orden->fecha_expiracion->isPast();

        return [
            'id' => $orden->id,
            'tipo' => $orden->tipo,
            'nomina_id' => $orden->nomina_microsip,
            'estatus' => $vencida ? 'vencida' : $orden->estatus,
            'mensaje' => $orden->mensaje,
            'agente' => $orden->agente?->only(['id', 'nombre']),
            'solicitado_por' => $orden->solicitante?->only(['id', 'nombre']),
            'fecha_creacion' => $orden->fecha_creacion?->setTimezone($zona)->toIso8601String(),
            'fecha_conclusion' => $orden->fecha_conclusion?->setTimezone($zona)->toIso8601String(),
            ...($conResultado ? ['resultado' => $orden->resultado] : []),
        ];
    }
}
