<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Http\Controllers\Controller;
use App\Http\Resources\CuentaResource;
use App\Http\Resources\PlanResource;
use App\Http\Resources\SuscripcionResource;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Estado de la suscripción para el administrador de cuenta. Disponible aun con la cuenta suspendida.
 */
class SuscripcionController extends Controller
{
    public function __invoke(Request $request, ServicioSuscripcion $suscripciones): JsonResponse
    {
        $cuenta = $request->user()->cuenta->load('ultimaSuscripcion.plan');
        $plan = $suscripciones->planVigente($cuenta);

        return response()->json([
            'cuenta' => CuentaResource::make($cuenta),
            'plan' => $plan ? PlanResource::make($plan) : null,
            'uso' => $suscripciones->uso($cuenta),
            'historial' => SuscripcionResource::collection(
                $cuenta->suscripciones()->with('plan')->latest('fecha_inicio')->get(),
            ),
        ]);
    }
}
