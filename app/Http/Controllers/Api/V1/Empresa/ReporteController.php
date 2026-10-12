<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Api\V1\Concerns\GeneraReportes;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Reportes\ContextoReporte;
use App\Reportes\Reporte;
use App\Servicios\ServicioReportes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Reportes de una empresa, limitados al ámbito del usuario. */
class ReporteController extends Controller
{
    use AplicaAmbito, GeneraReportes;

    public function __construct(private readonly ServicioReportes $reportes) {}

    public function index(Request $request, Empresa $empresa): JsonResponse
    {
        return response()->json(['data' => $this->catalogoPara($this->reportes, fn ($permiso) => $request->user()->can($permiso, $empresa))]);
    }

    public function mostrar(Request $request, Empresa $empresa, string $clave): JsonResponse
    {
        [$reporte, $contexto] = $this->preparar($request, $empresa, $clave);

        return $this->vista($this->reportes, $reporte, $contexto);
    }

    public function descargar(Request $request, Empresa $empresa, string $clave, string $formato): Response
    {
        [$reporte, $contexto] = $this->preparar($request, $empresa, $clave);

        return $this->exportar($this->reportes, $reporte, $contexto, $formato, $request->user());
    }

    /** @return array{0: Reporte, 1: ContextoReporte} */
    private function preparar(Request $request, Empresa $empresa, string $clave): array
    {
        $reporte = $this->reportes->reporte($clave);
        abort_unless($request->user()->can($reporte->permiso(), $empresa), 403);

        $datos = $this->validarFiltros($request, $empresa->zona_horaria);
        $empleados = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa);

        return [$reporte, $this->reportes->contexto($reporte, collect([$empresa]), $empleados, $datos)];
    }
}
