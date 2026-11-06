<?php

namespace App\Http\Controllers\Api\V1\AgenteMicrosip;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Models\AgenteMicrosip;
use App\Models\OrdenMicrosip;
use App\Servicios\ServicioVacacionesMicrosip;
use App\Support\CodigoVinculacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lo que usa el agente instalado en la PC de RH: vincularse, reportar que sigue vivo,
 * tomar una orden con el código que le pasó el portal y reportar su resultado.
 */
class AgenteMicrosipController extends Controller
{
    /** Canjea el código de un solo uso por la credencial del agente. */
    public function vincular(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'codigo' => ['required', 'string', 'max:20'],
            'nombre_equipo' => ['nullable', 'string', 'max:100'],
            'version' => ['nullable', 'string', 'max:20'],
        ], attributes: ['codigo' => 'código']);

        $agente = AgenteMicrosip::where('codigo_vinculacion_hash', CodigoVinculacion::hash($datos['codigo']))
            ->where('fecha_expiracion_codigo', '>', CarbonImmutable::now('UTC'))
            ->where('activo', true)
            ->with('empresa')
            ->first();

        if (! $agente) {
            throw new ErrorNegocio('CODIGO_INVALIDO', 'El código no es válido o ya venció. Genere otro en el portal.', 422);
        }

        $token = Str::random(64);
        $agente->update([
            'token_hash' => hash('sha256', $token),
            'codigo_vinculacion_hash' => null,
            'fecha_expiracion_codigo' => null,
            'fecha_vinculacion' => CarbonImmutable::now('UTC'),
            'fecha_ultimo_uso' => CarbonImmutable::now('UTC'),
            'nombre_equipo' => $datos['nombre_equipo'] ?? null,
            'version' => $datos['version'] ?? null,
        ]);

        return response()->json(['token' => $token, 'agente' => $this->datosAgente($agente)], 201);
    }

    /** "Sigo vivo": el portal lo muestra en línea. */
    public function latido(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre_equipo' => ['nullable', 'string', 'max:100'],
            'version' => ['nullable', 'string', 'max:20'],
        ]);

        /** @var AgenteMicrosip $agente */
        $agente = $request->attributes->get('agente');
        $agente->forceFill([...array_filter($datos), 'fecha_ultimo_uso' => CarbonImmutable::now('UTC')])->saveQuietly();

        return response()->json(['data' => $this->datosAgente($agente)]);
    }

    /**
     * Toma la orden cuyo código le pasó el portal. Sólo una vez, sólo vigente y sólo de su empresa:
     * el agente ejecuta lo que dice Kron, no lo que mande el navegador.
     */
    public function tomarOrden(Request $request): JsonResponse
    {
        $datos = $request->validate(['codigo' => ['required', 'string', 'max:100']]);

        /** @var AgenteMicrosip $agente */
        $agente = $request->attributes->get('agente');

        $orden = DB::transaction(function () use ($agente, $datos) {
            $orden = OrdenMicrosip::where('codigo_hash', hash('sha256', $datos['codigo']))
                ->where('empresa_id', $agente->empresa_id)
                ->lockForUpdate()
                ->first();

            if (! $orden || $orden->estatus !== 'pendiente' || $orden->fecha_expiracion->isPast()) {
                throw new ErrorNegocio('ORDEN_INVALIDA', 'La orden no existe, ya se usó o venció. Vuelva a intentarlo desde el portal.', 422);
            }

            $orden->update([
                'estatus' => 'tomada',
                'agente_microsip_id' => $agente->id,
                'codigo_hash' => null,
                'fecha_toma' => CarbonImmutable::now('UTC'),
            ]);

            return $orden;
        });

        $orden->load('solicitante');

        return response()->json(['data' => [
            'id' => $orden->id,
            'tipo' => $orden->tipo,
            'nomina_id' => $orden->nomina_microsip,
            'contenido' => $orden->contenido,
            'solicitado_por' => $orden->solicitante->nombre,
        ]]);
    }

    /** El agente reporta cómo terminó la orden (sólo una vez, sólo las que él tomó). */
    public function reportarResultado(Request $request, OrdenMicrosip $orden): JsonResponse
    {
        $datos = $request->validate([
            'exito' => ['required', 'boolean'],
            'mensaje' => ['nullable', 'string', 'max:500'],
            'resultado' => ['nullable', 'array'],
        ]);

        /** @var AgenteMicrosip $agente */
        $agente = $request->attributes->get('agente');
        if ($orden->agente_microsip_id !== $agente->id || $orden->estatus !== 'tomada') {
            throw new ErrorNegocio('ORDEN_INVALIDA', 'La orden no está en curso en este agente.', 422);
        }

        $orden->update([
            'estatus' => $datos['exito'] ? 'completada' : 'fallida',
            'mensaje' => $datos['mensaje'] ?? null,
            'resultado' => $datos['resultado'] ?? null,
            'fecha_conclusion' => CarbonImmutable::now('UTC'),
        ]);

        // Vacaciones registradas o quitadas en Microsip: se anota en cada solicitud de Kron.
        if ($orden->tipo === 'vacaciones' && $orden->estatus === 'completada') {
            app(ServicioVacacionesMicrosip::class)->aplicarResultado($orden);
        }

        return response()->json(['data' => ['id' => $orden->id, 'estatus' => $orden->estatus]]);
    }

    private function datosAgente(AgenteMicrosip $agente): array
    {
        return [
            'id' => $agente->id,
            'nombre' => $agente->nombre,
            'empresa' => ['id' => $agente->empresa->id, 'nombre' => $agente->empresa->nombre],
        ];
    }
}
