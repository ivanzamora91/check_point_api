<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Cuenta;
use App\Models\SesionSoporte;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Modo soporte: el administrador del sistema consulta, en sólo lectura y por tiempo limitado, las empresas de
 * una cuenta. Se audita en sesiones_soporte / accesos_soporte (plataforma), no en la bitácora del cliente.
 */
class SoporteController extends Controller
{
    /** Abre una sesión (cierra la que estuviera abierta desde este mismo inicio de sesión). */
    public function iniciar(Request $request, Cuenta $cuenta): JsonResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:10', 'max:255'],
            'minutos' => ['required', 'integer', Rule::in(SesionSoporte::DURACIONES)],
        ]);
        $usuario = $request->user();
        $ahora = CarbonImmutable::now();

        SesionSoporte::vigentes()->delAcceso($usuario)->update(['fecha_cierre' => $ahora]);

        $sesion = SesionSoporte::create([
            'usuario_id' => $usuario->id,
            'token_id' => $usuario->idTokenActual(),
            'cuenta_id' => $cuenta->id,
            'motivo' => $datos['motivo'],
            'fecha_inicio' => $ahora,
            'fecha_vencimiento' => $ahora->addMinutes((int) $datos['minutos']),
            'ip' => $request->ip(),
        ]);
        $usuario->olvidarAccesos();

        $empresas = $cuenta->empresas()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']);

        return response()->json(['data' => [...$this->sesion($sesion->load('cuenta', 'usuario')), 'empresas' => $empresas]], 201);
    }

    /** Termina la sesión vigente abierta desde este inicio de sesión. */
    public function cerrar(Request $request): Response
    {
        SesionSoporte::vigentes()->delAcceso($request->user())->update(['fecha_cierre' => CarbonImmutable::now()]);

        return response()->noContent();
    }

    /** Historial de sesiones sobre una cuenta, con cuántas consultas hubo en cada una. */
    public function historial(Cuenta $cuenta): JsonResponse
    {
        $sesiones = SesionSoporte::where('cuenta_id', $cuenta->id)
            ->with('usuario', 'cuenta')
            ->withCount('accesos')
            ->latest('fecha_inicio')
            ->limit(50)
            ->get();

        return response()->json(['data' => $sesiones->map(fn (SesionSoporte $s) => [...$this->sesion($s), 'consultas' => $s->accesos_count])]);
    }

    /** Detalle de las consultas de una sesión. */
    public function accesos(Cuenta $cuenta, SesionSoporte $sesion): JsonResponse
    {
        abort_unless($sesion->cuenta_id === $cuenta->id, 404);

        $accesos = $sesion->accesos()->with('empresa:id,nombre')->latest('fecha_creacion')->limit(500)->get();

        return response()->json(['data' => $accesos->map(fn ($a) => [
            'metodo' => $a->metodo,
            'ruta' => $a->ruta,
            'empresa' => $a->empresa?->nombre,
            'codigo_respuesta' => $a->codigo_respuesta,
            'fecha' => $a->fecha_creacion?->toIso8601String(),
        ])]);
    }

    private function sesion(SesionSoporte $sesion): array
    {
        return [
            'id' => $sesion->id,
            'cuenta' => ['id' => $sesion->cuenta->id, 'nombre' => $sesion->cuenta->nombre],
            'usuario' => $sesion->usuario?->nombre,
            'motivo' => $sesion->motivo,
            'fecha_inicio' => $sesion->fecha_inicio->toIso8601String(),
            'fecha_vencimiento' => $sesion->fecha_vencimiento->toIso8601String(),
            'fecha_cierre' => $sesion->fecha_cierre?->toIso8601String(),
            'vigente' => $sesion->estaVigente(),
        ];
    }
}
