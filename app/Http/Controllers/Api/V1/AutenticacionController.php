<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SolicitudCambioContrasena;
use App\Http\Requests\SolicitudInicioSesion;
use App\Http\Resources\UsuarioResource;
use App\Servicios\ServicioAutenticacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AutenticacionController extends Controller
{
    public function __construct(private readonly ServicioAutenticacion $autenticacion) {}

    public function iniciarSesion(SolicitudInicioSesion $request): JsonResponse
    {
        $resultado = $this->autenticacion->iniciarSesion(
            $request->input('usuario'),
            $request->input('contrasena'),
            $request->input('dispositivo'),
        );

        return response()->json([
            'token' => $resultado['token'],
            'usuario' => UsuarioResource::make($resultado['usuario']),
        ]);
    }

    public function yo(Request $request): UsuarioResource
    {
        return UsuarioResource::make($request->user());
    }

    public function cerrarSesion(Request $request): Response
    {
        $this->autenticacion->cerrarSesion($request->user());

        return response()->noContent();
    }

    public function cambiarContrasena(SolicitudCambioContrasena $request): Response
    {
        $this->autenticacion->cambiarContrasena(
            $request->user(),
            $request->input('contrasena_actual'),
            $request->input('contrasena_nueva'),
        );

        return response()->noContent();
    }
}
