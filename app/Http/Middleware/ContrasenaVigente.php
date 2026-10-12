<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorNegocio;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Obliga a cambiar la contraseña generada antes de usar el resto de la API.
 */
class ContrasenaVigente
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->debe_cambiar_contrasena) {
            throw new ErrorNegocio('CAMBIO_CONTRASENA_REQUERIDO', 'Debe cambiar su contraseña antes de continuar.', 403);
        }

        return $next($request);
    }
}
