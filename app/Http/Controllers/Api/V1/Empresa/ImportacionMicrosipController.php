<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Servicios\ServicioImportacionMicrosip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Importar empleados, departamentos y puestos desde Microsip (plan, sección 13.2). Como al exportar, el portal crea
 * una orden y pasa su código al agente de la PC; el agente lee Microsip y sube lo leído a Kron. Después el portal
 * muestra la revisión previa y RH la aplica.
 */
class ImportacionMicrosipController extends Controller
{
    public function __construct(private readonly ServicioImportacionMicrosip $servicio) {}

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $this->servicio->descartarPendientes($empresa);

        [$orden, $codigo] = OrdenMicrosip::emitir($empresa, 'importar', null, null, $request->user());

        return response()->json(['data' => ['id' => $orden->id], 'codigo' => $codigo], 201);
    }

    /** Revisión previa: qué se daría de alta, qué cambiaría y qué queda por revisar. */
    public function show(Empresa $empresa, OrdenMicrosip $orden): JsonResponse
    {
        return response()->json(['data' => ['id' => $orden->id, ...$this->servicio->revisar($orden->setRelation('empresa', $empresa))]]);
    }

    public function aplicar(Request $request, Empresa $empresa, OrdenMicrosip $orden): JsonResponse
    {
        $resumen = $this->servicio->aplicar($orden->setRelation('empresa', $empresa), $request->user());

        return response()->json(['data' => ['id' => $orden->id, 'resumen' => $resumen]]);
    }
}
