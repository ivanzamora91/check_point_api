<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Requests\Empresa\SolicitudCatalogo;
use App\Http\Resources\CatalogoResource;
use App\Models\Empresa;
use App\Models\Puesto;
use Illuminate\Http\Response;

class PuestoController extends CatalogoController
{
    protected function relacion(): string
    {
        return 'puestos';
    }

    protected function articulo(): string
    {
        return 'el puesto';
    }

    public function update(SolicitudCatalogo $request, Empresa $empresa, Puesto $puesto): CatalogoResource
    {
        return $this->actualizar($request, $puesto);
    }

    public function destroy(Empresa $empresa, Puesto $puesto): Response
    {
        return $this->eliminar($puesto);
    }
}
