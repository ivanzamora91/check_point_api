<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudCatalogo;
use App\Http\Resources\CatalogoResource;
use App\Models\Empresa;
use App\Models\ModeloBase;
use App\Models\UsuarioAmbito;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Base de divisiones, departamentos y puestos.
 * Sólo se eliminan si ningún empleado los usa (ni en su historial); si no, se desactivan.
 */
abstract class CatalogoController extends Controller
{
    /** Relación en Empresa: divisiones | departamentos | puestos. */
    abstract protected function relacion(): string;

    /** "la división", "el departamento", "el puesto" (para mensajes). */
    abstract protected function articulo(): string;

    /** Tipo en usuarios_ambitos, si el catálogo puede limitar la vista de un usuario. */
    protected function tipoAmbito(): ?string
    {
        return null;
    }

    /** @return list<string> */
    protected function relacionesListado(): array
    {
        return [];
    }

    public function index(Empresa $empresa): AnonymousResourceCollection
    {
        return CatalogoResource::collection(
            $empresa->{$this->relacion()}()
                ->with($this->relacionesListado())
                ->withCount('asignacionesVigentes')
                ->orderByDesc('activo')
                ->orderBy('nombre')
                ->get(),
        );
    }

    public function store(SolicitudCatalogo $request, Empresa $empresa): CatalogoResource
    {
        $registro = $empresa->{$this->relacion()}()->create($request->validated());

        return CatalogoResource::make($registro->load($this->relacionesListado())->loadCount('asignacionesVigentes'));
    }

    protected function actualizar(SolicitudCatalogo $request, ModeloBase $registro): CatalogoResource
    {
        $registro->update($request->validated());

        return CatalogoResource::make($registro->load($this->relacionesListado())->loadCount('asignacionesVigentes'));
    }

    protected function eliminar(ModeloBase $registro): Response
    {
        $this->validarSinUso($registro);

        // Sin referencias: se borra de verdad para que el nombre y la clave se puedan reutilizar.
        $registro->forceDelete();

        return response()->noContent();
    }

    /** Otras dependencias propias del catálogo (p. ej. departamentos de una división). */
    protected function validarDependencias(ModeloBase $registro): void {}

    private function validarSinUso(ModeloBase $registro): void
    {
        $articulo = $this->articulo();
        $actuales = $registro->asignacionesVigentes()->count();

        if ($actuales > 0) {
            throw new ErrorNegocio(
                'CATALOGO_EN_USO',
                "No se puede eliminar {$articulo}: lo tienen asignado {$actuales} empleado(s). Cámbielos primero o desactívelo.",
                422,
            );
        }

        $enHistorial = $registro->asignaciones()->distinct()->count('empleado_id');

        if ($enHistorial > 0) {
            throw new ErrorNegocio(
                'CATALOGO_EN_USO',
                "No se puede eliminar {$articulo}: aparece en el historial de {$enHistorial} empleado(s), que se usa para calcular asistencias pasadas. Desactívelo en su lugar.",
                422,
            );
        }

        $this->validarDependencias($registro);

        if ($tipo = $this->tipoAmbito()) {
            $usuarios = UsuarioAmbito::where('tipo', $tipo)->where('referencia_id', $registro->getKey())->count();

            if ($usuarios > 0) {
                throw new ErrorNegocio(
                    'CATALOGO_EN_USO',
                    "No se puede eliminar {$articulo}: limita lo que ven {$usuarios} usuario(s). Quítelo de sus accesos primero.",
                    422,
                );
            }
        }
    }
}
