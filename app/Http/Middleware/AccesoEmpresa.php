<?php

namespace App\Http\Middleware;

use App\Models\Empresa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifica que la empresa de la ruta ({empresa}) esté dentro del ámbito del usuario.
 * Responde 404 para no revelar la existencia de empresas ajenas.
 */
class AccesoEmpresa
{
    public function handle(Request $request, Closure $next): Response
    {
        $empresa = $request->route('empresa');

        if ($empresa !== null) {
            $empresa = $empresa instanceof Empresa ? $empresa : (int) $empresa;

            abort_unless($request->user()?->puedeAccederEmpresa($empresa), 404);
        }

        return $next($request);
    }
}
