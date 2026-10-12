<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Exports\ReporteExcel;
use App\Models\Incidencia;
use App\Models\Usuario;
use App\Reportes\ContextoReporte;
use App\Reportes\Reporte;
use App\Servicios\ServicioReportes;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/** Validación de filtros, vista JSON y exportación (Excel/PDF) comunes a los reportes de empresa y de cuenta. */
trait GeneraReportes
{
    /** PDF pesado de generar: se corta antes que Excel. */
    private const MAXIMO_PDF = 3000;

    /** Catálogo visible para el usuario (auditoría requiere su propio permiso). */
    protected function catalogoPara(ServicioReportes $reportes, callable $puede): array
    {
        return collect($reportes->catalogo())
            ->filter(fn (Reporte $r) => $puede($r->permiso()))
            ->map(fn (Reporte $r) => [
                'clave' => $r->clave(),
                'titulo' => $r->titulo(),
                'descripcion' => $r->descripcion(),
                'filtros' => $r->filtros(),
            ])
            ->values()
            ->all();
    }

    protected function validarFiltros(Request $request, string $zona): array
    {
        $hoy = CarbonImmutable::now($zona);
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'division_id' => ['nullable', 'integer'],
            'departamento_id' => ['nullable', 'integer'],
            'puesto_id' => ['nullable', 'integer'],
            'empleado_id' => ['nullable', 'integer'],
            'turno_id' => ['nullable', 'integer'],
            'incidencia_tipo' => ['nullable', Rule::in(Incidencia::TIPOS)],
            'incidencia_estatus' => ['nullable', Rule::in([Incidencia::ABIERTA, Incidencia::JUSTIFICADA, Incidencia::RESUELTA, Incidencia::DESCARTADA])],
        ]);

        $datos['hasta'] ??= $hoy->toDateString();
        $datos['desde'] ??= CarbonImmutable::parse($datos['hasta'])->subDays(6)->toDateString();

        abort_if(
            CarbonImmutable::parse($datos['desde'])->diffInDays(CarbonImmutable::parse($datos['hasta'])) > 366,
            422,
            'El periodo puede ser de hasta un año.',
        );

        return $datos;
    }

    protected function vista(ServicioReportes $reportes, Reporte $reporte, ContextoReporte $contexto): JsonResponse
    {
        $resultado = $reportes->generar($reporte, $contexto);

        return response()->json([
            'reporte' => ['clave' => $reporte->clave(), 'titulo' => $reporte->titulo(), 'descripcion' => $reporte->descripcion(), 'filtros' => $reporte->filtros()],
            'columnas' => collect($resultado['columnas'])->map(fn ($c, $clave) => ['clave' => $clave, 'etiqueta' => $c[0], 'tipo' => $c[1]])->values(),
            'filas' => $resultado['filas'],
            'truncado' => $resultado['truncado'],
            'periodo' => ['desde' => $contexto->desde, 'hasta' => $contexto->hasta],
        ]);
    }

    protected function exportar(ServicioReportes $reportes, Reporte $reporte, ContextoReporte $contexto, string $formato, Usuario $usuario): Response
    {
        $limite = $formato === 'pdf' ? self::MAXIMO_PDF : ServicioReportes::MAXIMO_EXPORTACION;
        $resultado = $reportes->generar($reporte, $contexto, $limite);
        $archivo = Str::slug($reporte->titulo()).'_'.$contexto->desde.'_'.$contexto->hasta;

        if ($formato === 'excel') {
            return Excel::download(new ReporteExcel($reporte->titulo(), $resultado['columnas'], $resultado['filas']), "{$archivo}.xlsx");
        }

        $zona = $contexto->empresas->first()->zona_horaria;

        return Pdf::loadView('pdf.reporte', [
            'titulo' => $reporte->titulo(),
            'empresas' => $contexto->empresas->pluck('nombre')->implode(', '),
            'periodo' => CarbonImmutable::parse($contexto->desde)->format('d/m/Y').' – '.CarbonImmutable::parse($contexto->hasta)->format('d/m/Y'),
            'filtros' => $this->describirFiltros($contexto),
            'columnas' => $resultado['columnas'],
            'filas' => $resultado['filas'],
            'truncado' => $resultado['truncado'],
            'generado' => CarbonImmutable::now($zona)->format('d/m/Y H:i'),
            'usuario' => $usuario->nombre,
        ])->setPaper('letter', count($resultado['columnas']) > 6 ? 'landscape' : 'portrait')
            ->setOption('isFontSubsettingEnabled', true)
            ->download("{$archivo}.pdf");
    }

    private function describirFiltros(ContextoReporte $contexto): ?string
    {
        $partes = array_filter([
            $contexto->filtro('incidencia_tipo') ? 'Tipo: '.$contexto->filtro('incidencia_tipo') : null,
            $contexto->filtro('incidencia_estatus') ? 'Estado: '.$contexto->filtro('incidencia_estatus') : null,
        ]);

        return $partes ? implode(' · ', $partes) : null;
    }

    /** @param  Collection<int, mixed>  $empresas */
    protected function zonaDe(Collection $empresas): string
    {
        return $empresas->first()?->zona_horaria ?? config('checkpoint.zona_horaria');
    }
}
