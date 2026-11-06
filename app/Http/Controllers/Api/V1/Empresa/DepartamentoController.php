<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Requests\Empresa\SolicitudCatalogo;
use App\Http\Resources\CatalogoResource;
use App\Models\Departamento;
use App\Models\Empresa;
use App\Models\UsuarioAmbito;
use Illuminate\Http\Response;

class DepartamentoController extends CatalogoController
{
    protected function relacion(): string
    {
        return 'departamentos';
    }

    protected function articulo(): string
    {
        return 'el departamento';
    }

    protected function tipoAmbito(): ?string
    {
        return UsuarioAmbito::DEPARTAMENTO;
    }

    protected function relacionesListado(): array
    {
        return ['division', 'jefe.usuario'];
    }

    public function update(SolicitudCatalogo $request, Empresa $empresa, Departamento $departamento): CatalogoResource
    {
        return $this->actualizar($request, $departamento);
    }

    public function destroy(Empresa $empresa, Departamento $departamento): Response
    {
        return $this->eliminar($departamento);
    }
}
