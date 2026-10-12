<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Servicios\GeneradorContrasena;
use App\Servicios\ServicioAuditoria;
use Illuminate\Http\JsonResponse;

class UsuarioController extends Controller
{
    /**
     * Soporte: genera una contraseña temporal (p. ej. si el administrador de cuenta perdió la suya).
     */
    public function restablecerContrasena(Usuario $usuario, GeneradorContrasena $generador, ServicioAuditoria $auditoria): JsonResponse
    {
        abort_if($usuario->esAdministradorSistema(), 403);

        $contrasena = $generador->temporal();

        $usuario->forceFill([
            'contrasena' => $contrasena,
            'debe_cambiar_contrasena' => true,
            'intento_fallido' => 0,
            'bloqueado_hasta' => null,
        ])->save();

        $usuario->tokens()->delete();
        $auditoria->registrar('restablecer_contrasena', $usuario);

        return response()->json([
            'usuario' => $usuario->only(['id', 'nombre', 'correo', 'codigo_acceso']),
            'contrasena_temporal' => $contrasena,
        ]);
    }
}
