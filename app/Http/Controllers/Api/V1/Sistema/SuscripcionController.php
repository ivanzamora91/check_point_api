<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sistema\SolicitudRenovacion;
use App\Http\Resources\CuentaResource;
use App\Http\Resources\SuscripcionResource;
use App\Models\Cuenta;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\JsonResponse;

class SuscripcionController extends Controller
{
    /** Registra una renovación (el cobro se confirma fuera del sistema). */
    public function store(SolicitudRenovacion $request, Cuenta $cuenta, ServicioSuscripcion $suscripciones): JsonResponse
    {
        $suscripcion = $suscripciones->renovar($cuenta, $request->validated(), $request->user());

        return response()->json([
            'data' => SuscripcionResource::make($suscripcion->load('plan', 'registrador')),
            'cuenta' => CuentaResource::make($cuenta->refresh()->load('ultimaSuscripcion.plan')),
        ], 201);
    }
}
