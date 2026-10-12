<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Kiosco;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Administración de kioscos: alta, código de vinculación (se muestra una sola vez) y desactivación. */
class KioscoController extends Controller
{
    /** El código de vinculación vence pronto: sólo sirve para configurar el dispositivo. */
    private const HORAS_CODIGO = 24;

    public function index(Empresa $empresa): JsonResponse
    {
        $kioscos = $empresa->kioscos()->with('ubicacion')->orderByDesc('activo')->orderBy('nombre')->get();

        return response()->json(['data' => $kioscos->map(fn (Kiosco $k) => $this->datos($k))]);
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate($this->reglas($empresa));

        $kiosco = $empresa->kioscos()->create([...$datos, 'registrado_por' => $request->user()->id]);

        return response()->json(['data' => $this->datos($kiosco), 'codigo' => $this->nuevoCodigo($kiosco)], 201);
    }

    public function update(Request $request, Empresa $empresa, Kiosco $kiosco): JsonResponse
    {
        $datos = $request->validate([...$this->reglas($empresa, $kiosco), 'activo' => ['sometimes', 'boolean']]);

        // Al desactivarlo se invalida su credencial: para volver a usarlo hay que vincularlo de nuevo.
        if (($datos['activo'] ?? true) === false) {
            $datos += ['token_hash' => null, 'codigo_vinculacion_hash' => null, 'fecha_expiracion_codigo' => null];
        }

        $kiosco->update($datos);

        return response()->json(['data' => $this->datos($kiosco)]);
    }

    /** Genera otro código (p. ej. para cambiar de tableta). El dispositivo anterior deja de servir al usarse. */
    public function codigo(Empresa $empresa, Kiosco $kiosco): JsonResponse
    {
        abort_unless($kiosco->activo, 422, 'Active el kiosco antes de vincularlo.');

        return response()->json(['codigo' => $this->nuevoCodigo($kiosco), 'data' => $this->datos($kiosco->refresh())]);
    }

    private function reglas(Empresa $empresa, ?Kiosco $kiosco = null): array
    {
        return [
            'nombre' => [$kiosco ? 'sometimes' : 'required', 'string', 'max:100',
                Rule::unique('kioscos')->where('empresa_id', $empresa->id)->ignore($kiosco?->id)],
            'ubicacion_laboral_id' => ['nullable', 'integer',
                Rule::exists('ubicaciones_laborales', 'id')->where('empresa_id', $empresa->id)->whereNull('fecha_eliminacion')],
        ];
    }

    /** "K7Q2-M9XD": 8 caracteres sin 0/O ni 1/I para dictarlo sin confusiones. */
    private function nuevoCodigo(Kiosco $kiosco): string
    {
        $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codigo = '';
        for ($i = 0; $i < 8; $i++) {
            $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
        }

        $kiosco->update([
            'codigo_vinculacion_hash' => hash('sha256', $codigo),
            'fecha_expiracion_codigo' => CarbonImmutable::now('UTC')->addHours(self::HORAS_CODIGO),
        ]);

        return substr($codigo, 0, 4).'-'.substr($codigo, 4);
    }

    private function datos(Kiosco $kiosco): array
    {
        $zona = $kiosco->empresa->zona_horaria;

        return [
            'id' => $kiosco->id,
            'nombre' => $kiosco->nombre,
            'ubicacion' => $kiosco->ubicacion?->only(['id', 'nombre']),
            'activo' => $kiosco->activo,
            'vinculado' => $kiosco->token_hash !== null,
            'codigo_vigente_hasta' => $kiosco->fecha_expiracion_codigo?->isFuture() ? $kiosco->fecha_expiracion_codigo->setTimezone($zona)->toIso8601String() : null,
            'fecha_vinculacion' => $kiosco->fecha_vinculacion?->setTimezone($zona)->toIso8601String(),
            'fecha_ultimo_uso' => $kiosco->fecha_ultimo_uso?->setTimezone($zona)->toIso8601String(),
        ];
    }
}
