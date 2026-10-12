<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Http\Controllers\Api\V1\Concerns\GeneraReportes;
use App\Http\Controllers\Controller;
use App\Models\Empleado;
use App\Reportes\ContextoReporte;
use App\Reportes\Reporte;
use App\Servicios\ServicioReportes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Reportes consolidados del grupo: todas las empresas de la cuenta (o las elegidas). */
class ReporteController extends Controller
{
    use GeneraReportes;

    public function __construct(private readonly ServicioReportes $reportes) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->catalogoPara($this->reportes, fn () => true)]);
    }

    public function mostrar(Request $request, string $clave): JsonResponse
    {
        [$reporte, $contexto] = $this->preparar($request, $clave);

        return $this->vista($this->reportes, $reporte, $contexto);
    }

    public function descargar(Request $request, string $clave, string $formato): Response
    {
        [$reporte, $contexto] = $this->preparar($request, $clave);

        return $this->exportar($this->reportes, $reporte, $contexto, $formato, $request->user());
    }

    /** @return array{0: Reporte, 1: ContextoReporte} */
    private function preparar(Request $request, string $clave): array
    {
        $reporte = $this->reportes->reporte($clave);
        $request->validate(['empresa_ids' => ['nullable', 'array'], 'empresa_ids.*' => ['integer']]);

        $empresas = $request->user()->cuenta->empresas()
            ->where('activo', true)
            ->when($request->input('empresa_ids'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('nombre')
            ->get();
        abort_if($empresas->isEmpty(), 422, 'No hay empresas para consolidar.');

        $datos = $this->validarFiltros($request, $this->zonaDe($empresas));
        $empleados = Empleado::query()->whereIn('empresa_id', $empresas->pluck('id'));

        return [$reporte, $this->reportes->contexto($reporte, $empresas, $empleados, $datos)];
    }
}
