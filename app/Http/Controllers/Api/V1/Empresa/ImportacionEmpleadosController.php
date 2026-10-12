<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exports\PlantillaEmpleados;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudImportacion;
use App\Imports\LecturaEmpleados;
use App\Models\Empresa;
use App\Servicios\ServicioImportacionEmpleados;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ImportacionEmpleadosController extends Controller
{
    public function plantilla(Empresa $empresa): BinaryFileResponse
    {
        return Excel::download(new PlantillaEmpleados, "plantilla_empleados_{$empresa->clave}.xlsx");
    }

    /**
     * Con solo_validar=1 únicamente revisa el archivo. Sin él, importa si no hay errores (todo o nada).
     */
    public function store(SolicitudImportacion $request, Empresa $empresa, ServicioImportacionEmpleados $servicio): JsonResponse
    {
        $hojas = Excel::toArray(new LecturaEmpleados, $request->file('archivo'));

        $resultado = $servicio->procesar(
            $empresa,
            $hojas[0] ?? [],
            $request->boolean('crear_catalogos'),
            $request->boolean('solo_validar'),
            $request->user(),
        );

        return response()->json($resultado, $resultado['errores'] === [] ? 200 : 422);
    }
}
