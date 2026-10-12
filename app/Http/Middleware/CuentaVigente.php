<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorNegocio;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea la operación cuando la cuenta del usuario está suspendida o cancelada.
 */
class CuentaVigente
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario && ! $usuario->esAdministradorSistema() && ! $usuario->cuenta?->permiteOperar()) {
            throw new ErrorNegocio('CUENTA_SUSPENDIDA', 'La cuenta no está vigente. Contacte al administrador de su cuenta.', 423);
        }

        return $next($request);
    }
}
