<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\AgenteMicrosip;
use App\Models\Empresa;
use App\Support\CodigoVinculacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Administración de agentes de Microsip: alta, código de vinculación (se muestra una sola vez) y desactivación. */
class AgenteMicrosipController extends Controller
{
    /** El código sólo sirve para instalar el agente: vence pronto. */
    private const HORAS_CODIGO = 24;

    public function index(Empresa $empresa): JsonResponse
    {
        $agentes = $empresa->agentesMicrosip()->orderByDesc('activo')->orderBy('nombre')->get();

        return response()->json(['data' => $agentes->map(fn (AgenteMicrosip $a) => $this->datos($a))]);
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate($this->reglas($empresa));

        $agente = $empresa->agentesMicrosip()->create([...$datos, 'registrado_por' => $request->user()->id]);

        return response()->json(['data' => $this->datos($agente), 'codigo' => $this->nuevoCodigo($agente)], 201);
    }

    public function update(Request $request, Empresa $empresa, AgenteMicrosip $agente): JsonResponse
    {
        $datos = $request->validate([...$this->reglas($empresa, $agente), 'activo' => ['sometimes', 'boolean']]);

        // Al desactivarlo se invalida su credencial: para volver a usarlo hay que vincularlo de nuevo.
        if (($datos['activo'] ?? true) === false) {
            $datos += ['token_hash' => null, 'codigo_vinculacion_hash' => null, 'fecha_expiracion_codigo' => null];
        }

        $agente->update($datos);

        return response()->json(['data' => $this->datos($agente)]);
    }

    /** Otro código (p. ej. al cambiar de PC). La credencial anterior deja de servir al usarse. */
    public function codigo(Empresa $empresa, AgenteMicrosip $agente): JsonResponse
    {
        abort_unless($agente->activo, 422, 'Active el agente antes de vincularlo.');

        return response()->json(['codigo' => $this->nuevoCodigo($agente), 'data' => $this->datos($agente->refresh())]);
    }

    private function reglas(Empresa $empresa, ?AgenteMicrosip $agente = null): array
    {
        return [
            'nombre' => [$agente ? 'sometimes' : 'required', 'string', 'max:100',
                Rule::unique('agentes_microsip')->where('empresa_id', $empresa->id)->ignore($agente?->id)],
        ];
    }

    private function nuevoCodigo(AgenteMicrosip $agente): string
    {
        ['codigo' => $codigo, 'hash' => $hash] = CodigoVinculacion::generar();

        $agente->update([
            'codigo_vinculacion_hash' => $hash,
            'fecha_expiracion_codigo' => CarbonImmutable::now('UTC')->addHours(self::HORAS_CODIGO),
        ]);

        return $codigo;
    }

    private function datos(AgenteMicrosip $agente): array
    {
        $zona = $agente->empresa->zona_horaria;

        return [
            'id' => $agente->id,
            'nombre' => $agente->nombre,
            'nombre_equipo' => $agente->nombre_equipo,
            'version' => $agente->version,
            'activo' => $agente->activo,
            'vinculado' => $agente->token_hash !== null,
            'en_linea' => $agente->enLinea(),
            'codigo_vigente_hasta' => $agente->fecha_expiracion_codigo?->isFuture() ? $agente->fecha_expiracion_codigo->setTimezone($zona)->toIso8601String() : null,
            'fecha_vinculacion' => $agente->fecha_vinculacion?->setTimezone($zona)->toIso8601String(),
            'fecha_ultimo_uso' => $agente->fecha_ultimo_uso?->setTimezone($zona)->toIso8601String(),
        ];
    }
}
