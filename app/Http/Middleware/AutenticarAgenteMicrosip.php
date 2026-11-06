<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorNegocio;
use App\Models\AgenteMicrosip;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El agente de Microsip no es un usuario: se identifica con su credencial (Bearer) obtenida al vincularlo.
 * Un agente desactivado o de una cuenta suspendida no puede tomar órdenes.
 */
class AutenticarAgenteMicrosip
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $agente = $token ? AgenteMicrosip::where('token_hash', hash('sha256', $token))->with('empresa.cuenta')->first() : null;

        if (! $agente || ! $agente->activo || ! $agente->empresa->activo) {
            throw new ErrorNegocio('AGENTE_NO_AUTORIZADO', 'Este agente no está vinculado o fue desactivado.', 401);
        }

        if (! $agente->empresa->cuenta?->permiteOperar()) {
            throw new ErrorNegocio('CUENTA_SUSPENDIDA', 'El servicio de la empresa está suspendido.', 423);
        }

        if (! $agente->fecha_ultimo_uso || $agente->fecha_ultimo_uso->diffInMinutes(CarbonImmutable::now()) >= 5) {
            $agente->forceFill(['fecha_ultimo_uso' => CarbonImmutable::now('UTC')])->saveQuietly();
        }

        $request->attributes->set('agente', $agente);

        return $next($request);
    }
}
