<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consulta de empresas dentro del ámbito del usuario. La administración completa llega en la fase 2.
 */
class EmpresaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $empresas = $request->user()->empresasAccesibles()
            ->orderBy('nombre')
            ->paginate(50, ['id', 'cuenta_id', 'clave', 'nombre', 'razon_social', 'rfc', 'zona_horaria', 'activo']);

        return response()->json($empresas);
    }

    public function show(Empresa $empresa): JsonResponse
    {
        return response()->json(['data' => $empresa]);
    }
}
