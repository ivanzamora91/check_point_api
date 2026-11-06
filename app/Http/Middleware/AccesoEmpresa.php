<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorNegocio;
use App\Models\AccesoSoporte;
use App\Models\Empresa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifica que la empresa de la ruta ({empresa}) esté dentro del ámbito del usuario.
 * Responde 404 para no revelar la existencia de empresas ajenas.
 *
 * Modo soporte (administrador del sistema con sesión vigente): sólo lectura, cada consulta queda en
 * accesos_soporte y la petición se marca para que nada se escriba en la bitácora del cliente.
 */
class AccesoEmpresa
{
    /** Atributo de la petición que lee ServicioAuditoria. */
    public const MODO_SOPORTE = 'modo_soporte';

    public function handle(Request $request, Closure $next): Response
    {
        $empresa = $request->route('empresa');

        if ($empresa === null) {
            return $next($request);
        }

        $empresa = $empresa instanceof Empresa ? $empresa : (int) $empresa;
        $usuario = $request->user();

        abort_unless($usuario?->puedeAccederEmpresa($empresa), 404);

        $sesion = $usuario->sesionSoporteVigente();

        if ($sesion === null) {
            return $next($request);
        }

        $registrar = fn (int $codigo) => AccesoSoporte::create([
            'sesion_soporte_id' => $sesion->id,
            'empresa_id' => $empresa instanceof Empresa ? $empresa->getKey() : $empresa,
            'metodo' => $request->method(),
            'ruta' => substr('/'.$request->path().($request->getQueryString() ? '?'.$request->getQueryString() : ''), 0, 255),
            'codigo_respuesta' => $codigo,
        ]);

        // Los intentos de cambio también quedan registrados, aunque se rechacen.
        if (! $request->isMethodSafe()) {
            $registrar(403);

            throw new ErrorNegocio('SOPORTE_SOLO_LECTURA', 'El modo soporte es de sólo lectura: no se pueden hacer cambios.', 403);
        }

        $request->attributes->set(self::MODO_SOPORTE, true);
        $respuesta = $next($request);
        $registrar($respuesta->getStatusCode());

        return $respuesta;
    }
}
