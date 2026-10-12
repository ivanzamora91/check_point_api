<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Servicios\ServicioTableros;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tablero de la empresa (sólo con los empleados del ámbito del usuario). */
class TableroController extends Controller
{
    use AplicaAmbito;

    public function __invoke(Request $request, Empresa $empresa, ServicioTableros $tableros): JsonResponse
    {
        $empleados = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa);

        return response()->json(['data' => $tableros->empresa($empresa, $empleados)]);
    }
}
