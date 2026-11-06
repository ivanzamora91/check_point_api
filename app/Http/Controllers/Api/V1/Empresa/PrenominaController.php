<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Servicios\ServicioPrenomina;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Prenómina y exportación a Microsip (plan, sección 13.3). El periodo lo da la nómina abierta de Microsip
 * (el portal la lee del agente). Kron arma el lote con sus propios datos: el navegador sólo elige la nómina,
 * las opciones y a quién excluir.
 */
class PrenominaController extends Controller
{
    public function __construct(private readonly ServicioPrenomina $prenomina) {}

    public function show(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate($this->reglasPeriodo());
        $this->prenomina->validarAlcance($request->user(), $empresa);

        return response()->json(['data' => $this->calcular($empresa, $datos)]);
    }

    /** Crea la orden de exportar; el código (un solo uso, 10 minutos) se pasa al agente de la PC. */
    public function exportar(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            ...$this->reglasPeriodo(),
            'nomina_id' => ['required', 'integer', 'min:1'],
            'simular' => ['sometimes', 'boolean'],
            'septimo_con_vacaciones' => ['sometimes', Rule::in(['completo', 'proporcional'])],
            'capturas_manuales' => ['sometimes', Rule::in(['error', 'omitir', 'reemplazar'])],
            'excluir' => ['sometimes', 'array'],
            'excluir.*' => ['integer'],
        ]);
        $this->prenomina->validarAlcance($request->user(), $empresa);

        $empleados = $this->prenomina->lote($this->calcular($empresa, $datos), array_map('intval', $datos['excluir'] ?? []));
        if ($empleados === []) {
            throw new ErrorNegocio('PRENOMINA_VACIA', 'No hay faltas, horas extra ni vacaciones que exportar en este periodo.', 422);
        }

        [$orden, $codigo] = OrdenMicrosip::emitir($empresa, 'exportar', $datos['nomina_id'], [
            'nomina_id' => $datos['nomina_id'],
            'simular' => $request->boolean('simular'),
            'septimo_con_vacaciones' => $datos['septimo_con_vacaciones'] ?? 'completo',
            'capturas_manuales' => $datos['capturas_manuales'] ?? 'error',
            'empleados' => $empleados,
            // Para la bitácora: de qué periodo de Kron salió el lote.
            'periodo' => ['fecha_inicial' => $datos['fecha_inicial'], 'fecha_final' => $datos['fecha_final']],
        ], $request->user());

        return response()->json(['data' => ['id' => $orden->id, 'empleados' => count($empleados)], 'codigo' => $codigo], 201);
    }

    private function reglasPeriodo(): array
    {
        return [
            'fecha_inicial' => ['required', 'date_format:Y-m-d'],
            'fecha_final' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicial'],
            'descontar_retardos' => ['sometimes', 'boolean'],
        ];
    }

    private function calcular(Empresa $empresa, array $datos): array
    {
        return $this->prenomina->calcular($empresa, $datos['fecha_inicial'], $datos['fecha_final'], filter_var($datos['descontar_retardos'] ?? true, FILTER_VALIDATE_BOOL));
    }
}
