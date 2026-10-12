<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Requests\Empresa\SolicitudCatalogo;
use App\Http\Resources\CatalogoResource;
use App\Models\Division;
use App\Models\Empresa;
use App\Models\ModeloBase;
use App\Models\UsuarioAmbito;
use Illuminate\Http\Response;

class DivisionController extends CatalogoController
{
    protected function relacion(): string
    {
        return 'divisiones';
    }

    protected function articulo(): string
    {
        return 'la división';
    }

    protected function tipoAmbito(): ?string
    {
        return UsuarioAmbito::DIVISION;
    }

    protected function validarDependencias(ModeloBase $registro): void
    {
        $departamentos = $registro->departamentos()->count();

        if ($departamentos > 0) {
            throw new ErrorNegocio(
                'CATALOGO_EN_USO',
                "No se puede eliminar la división: tiene {$departamentos} departamento(s). Muévalos a otra división primero.",
                422,
            );
        }
    }

    public function update(SolicitudCatalogo $request, Empresa $empresa, Division $division): CatalogoResource
    {
        return $this->actualizar($request, $division);
    }

    public function destroy(Empresa $empresa, Division $division): Response
    {
        return $this->eliminar($division);
    }
}
