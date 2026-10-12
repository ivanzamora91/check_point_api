<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Servicios\ServicioTableros;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tablero consolidado del grupo: cada empresa y el total. */
class TableroController extends Controller
{
    public function __invoke(Request $request, ServicioTableros $tableros): JsonResponse
    {
        $empresas = $request->user()->cuenta->empresas()->where('activo', true)->orderBy('nombre')->get()
            ->map(fn (Empresa $e) => $tableros->empresa($e, $e->empleados()->getQuery(), detalle: false));

        $suma = fn (string $grupo) => collect($empresas->first()[$grupo] ?? [])
            ->keys()
            ->reject(fn ($clave) => $clave === 'fecha')
            ->mapWithKeys(fn ($clave) => [$clave => $empresas->sum(fn ($e) => $e[$grupo][$clave])]);

        return response()->json(['data' => [
            'empresas' => $empresas,
            'total' => ['hoy' => $suma('hoy'), 'ayer' => $suma('ayer'), 'pendientes' => $suma('pendientes')],
        ]]);
    }
}
