<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sistema\SolicitudMotivo;
use App\Http\Resources\CuentaResource;
use App\Models\Cuenta;
use App\Servicios\ServicioSuscripcion;

class EstatusCuentaController extends Controller
{
    public function __construct(private readonly ServicioSuscripcion $suscripciones) {}

    public function suspender(SolicitudMotivo $request, Cuenta $cuenta): CuentaResource
    {
        $this->suscripciones->suspender($cuenta, $request->validated('motivo'));

        return $this->respuesta($cuenta);
    }

    public function cancelar(SolicitudMotivo $request, Cuenta $cuenta): CuentaResource
    {
        $this->suscripciones->cancelar($cuenta, $request->validated('motivo'));

        return $this->respuesta($cuenta);
    }

    public function reactivar(SolicitudMotivo $request, Cuenta $cuenta): CuentaResource
    {
        $this->suscripciones->reactivar($cuenta, $request->validated('motivo'));

        return $this->respuesta($cuenta);
    }

    private function respuesta(Cuenta $cuenta): CuentaResource
    {
        return CuentaResource::make($cuenta->refresh()->load('ultimaSuscripcion.plan'));
    }
}
