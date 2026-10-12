<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exports\CredencialesEmpleados;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudLoteCredenciales;
use App\Http\Resources\LoteCredencialesResource;
use App\Jobs\GenerarLoteCredenciales;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\LoteCredenciales;
use App\Servicios\ServicioCredenciales;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CredencialesController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioCredenciales $credenciales) {}

    public function index(Empresa $empresa): AnonymousResourceCollection
    {
        return LoteCredencialesResource::collection(
            $empresa->lotesCredenciales()->with('generador')->latest('id')->limit(20)->get(),
        );
    }

    /**
     * Crea el lote y lo manda a la cola. Responde de inmediato con cuántos empleados abarca.
     */
    public function store(SolicitudLoteCredenciales $request, Empresa $empresa): JsonResponse
    {
        $filtro = $request->safe()->only(['alcance', 'departamento_id', 'empleado_ids']);
        $ambito = $request->user()->departamentosPermitidos($empresa->id);
        $alcanzados = $this->credenciales->consultaDelFiltro($empresa, $filtro, $ambito)->count();

        if ($alcanzados === 0) {
            return respuestaError('SIN_EMPLEADOS', 'No hay empleados en alta que coincidan con lo seleccionado.', 422);
        }

        $lote = LoteCredenciales::create([
            'empresa_id' => $empresa->id,
            'generado_por' => $request->user()->id,
            'filtro' => $filtro,
            'requiere_cambio_contrasena' => $request->boolean('requiere_cambio_contrasena', true),
            'total' => $alcanzados,
        ]);

        GenerarLoteCredenciales::dispatch($lote->id, $ambito);

        return LoteCredencialesResource::make($lote->refresh()->load('generador'))->response()->setStatusCode(202);
    }

    public function show(Empresa $empresa, LoteCredenciales $lote): LoteCredencialesResource
    {
        $this->asegurarDeEmpresa($empresa, $lote);

        return LoteCredencialesResource::make($lote->load('generador'));
    }

    public function pdf(Empresa $empresa, LoteCredenciales $lote): Response
    {
        $this->asegurarDeEmpresa($empresa, $lote);

        return Pdf::loadView('pdf.credenciales', [
            'empresa' => $empresa,
            'resultados' => $this->credenciales->resultados($lote),
            'requiereCambio' => $lote->requiere_cambio_contrasena,
        ])->setPaper('letter')
            // Sólo incrusta los caracteres usados de la fuente (1 MB → decenas de KB).
            ->setOption('isFontSubsettingEnabled', true)
            ->download("credenciales_{$empresa->clave}_{$lote->id}.pdf");
    }

    public function excel(Empresa $empresa, LoteCredenciales $lote): BinaryFileResponse
    {
        $this->asegurarDeEmpresa($empresa, $lote);

        return Excel::download(
            new CredencialesEmpleados($this->credenciales->resultados($lote)),
            "credenciales_{$empresa->clave}_{$lote->id}.xlsx",
        );
    }

    /** Genera o restablece el acceso de un empleado; la contraseña sólo se muestra en esta respuesta. */
    public function individual(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $request->validate(['requiere_cambio_contrasena' => ['sometimes', 'boolean']]);

        $credencial = $this->credenciales->generarParaEmpleado(
            $empleado,
            $request->boolean('requiere_cambio_contrasena', true),
            $request->user(),
        );

        return response()->json(['codigo_acceso' => $credencial['codigo'], 'contrasena' => $credencial['contrasena']]);
    }

    private function asegurarDeEmpresa(Empresa $empresa, LoteCredenciales $lote): void
    {
        abort_unless($lote->empresa_id === $empresa->id, 404);
    }
}
