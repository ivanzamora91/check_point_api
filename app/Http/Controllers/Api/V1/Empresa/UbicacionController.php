<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudUbicacion;
use App\Models\Empresa;
use App\Models\UbicacionLaboral;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Lugares autorizados para checar con GPS (punto + radio).
 */
class UbicacionController extends Controller
{
    private const CAMPOS = ['id', 'nombre', 'direccion', 'latitud', 'longitud', 'radio_metro', 'activo'];

    public function index(Empresa $empresa): JsonResponse
    {
        $ubicaciones = $empresa->ubicaciones()->orderByDesc('activo')->orderBy('nombre')->get();

        return response()->json(['data' => $ubicaciones->map(fn ($u) => $u->only(self::CAMPOS))]);
    }

    public function store(SolicitudUbicacion $request, Empresa $empresa): JsonResponse
    {
        $ubicacion = $empresa->ubicaciones()->create($request->validated());

        return response()->json(['data' => $ubicacion->only(self::CAMPOS)], 201);
    }

    public function update(SolicitudUbicacion $request, Empresa $empresa, UbicacionLaboral $ubicacion): JsonResponse
    {
        $ubicacion->update($request->validated());

        return response()->json(['data' => $ubicacion->only(self::CAMPOS)]);
    }

    /** Sólo si ninguna política la usa (ni en versiones pasadas); si no, se desactiva. */
    public function destroy(Empresa $empresa, UbicacionLaboral $ubicacion): Response
    {
        $politicas = $ubicacion->versionesPoliticas()->count();

        if ($politicas > 0) {
            throw new ErrorNegocio(
                'UBICACION_EN_USO',
                "No se puede eliminar: está en {$politicas} versión(es) de políticas de checada. Desactívela en su lugar.",
                422,
            );
        }

        $ubicacion->forceDelete();

        return response()->noContent();
    }
}
