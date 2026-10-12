<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cuenta\SolicitudEmpresa;
use App\Http\Resources\EmpresaResource;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Servicios\ServicioPoliticas;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Empresas del grupo, administradas por quien contrata la cuenta.
 */
class EmpresaController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return EmpresaResource::collection(
            $request->user()->cuenta->empresas()->orderByDesc('activo')->orderBy('nombre')->get(),
        );
    }

    public function store(SolicitudEmpresa $request, ServicioSuscripcion $suscripciones, ServicioPoliticas $politicas): EmpresaResource
    {
        $empresa = DB::transaction(function () use ($request, $suscripciones, $politicas) {
            // Bloqueo de la cuenta: dos altas simultáneas no pueden rebasar el límite del plan.
            $cuenta = Cuenta::lockForUpdate()->findOrFail($request->user()->cuenta_id);

            $suscripciones->validarLimiteEmpresas($cuenta);

            $empresa = $cuenta->empresas()->create($request->validated());
            $politicas->politicaEmpresa($empresa);

            return $empresa;
        });

        return EmpresaResource::make($empresa);
    }

    public function update(SolicitudEmpresa $request, Empresa $empresa): EmpresaResource
    {
        $this->asegurarPropia($request, $empresa);

        $empresa->update($request->validated());

        return EmpresaResource::make($empresa);
    }

    private function asegurarPropia(Request $request, Empresa $empresa): void
    {
        abort_unless($empresa->cuenta_id === $request->user()->cuenta_id, 404);
    }
}
