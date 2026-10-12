<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorNegocio;
use App\Models\Kiosco;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El kiosco no es un usuario: se identifica con su credencial de dispositivo (Bearer) obtenida al vincularlo.
 * Un kiosco desactivado o de una cuenta suspendida no puede registrar checadas.
 */
class AutenticarKiosco
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $kiosco = $token ? Kiosco::where('token_hash', hash('sha256', $token))->with('empresa.cuenta', 'ubicacion')->first() : null;

        if (! $kiosco || ! $kiosco->activo || ! $kiosco->empresa->activo) {
            throw new ErrorNegocio('KIOSCO_NO_AUTORIZADO', 'Este kiosco no está vinculado o fue desactivado.', 401);
        }

        if (! $kiosco->empresa->cuenta?->permiteOperar()) {
            throw new ErrorNegocio('CUENTA_SUSPENDIDA', 'El servicio de la empresa está suspendido.', 423);
        }

        // Basta con saber que sigue vivo; no se escribe en cada petición.
        if (! $kiosco->fecha_ultimo_uso || $kiosco->fecha_ultimo_uso->diffInMinutes(CarbonImmutable::now()) >= 5) {
            $kiosco->forceFill(['fecha_ultimo_uso' => CarbonImmutable::now('UTC')])->saveQuietly();
        }

        $request->attributes->set('kiosco', $kiosco);

        return $next($request);
    }
}
