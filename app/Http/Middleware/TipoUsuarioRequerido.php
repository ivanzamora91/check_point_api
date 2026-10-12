<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe una ruta a ciertos tipos de usuario. Uso: ->middleware('tipo:sistema') o 'tipo:cuenta'.
 */
class TipoUsuarioRequerido
{
    public function handle(Request $request, Closure $next, string ...$tipos): Response
    {
        abort_unless(in_array($request->user()?->tipo?->value, $tipos, true), 403);

        return $next($request);
    }
}
