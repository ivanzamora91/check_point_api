<?php

namespace App\Http\Controllers\Api\V1\Kiosco;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventoAsistenciaResource;
use App\Models\EventoAsistencia;
use App\Models\Kiosco;
use App\Servicios\Facial\ProveedorFacial;
use App\Servicios\ServicioEventoAsistencia;
use App\Support\CodigoVinculacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Lo que usa el dispositivo kiosco: vincularse con un código, consultar su estado y registrar checadas. */
class KioscoController extends Controller
{
    /** Motivos por los que no hay un rostro con el cual checar (no son errores del kiosco). */
    private const SIN_ROSTRO_USABLE = ['ROSTRO_NO_DETECTADO', 'VARIOS_ROSTROS', 'ROSTRO_PEQUENO'];

    /** Canjea el código de un solo uso por la credencial del dispositivo. */
    public function vincular(Request $request): JsonResponse
    {
        $datos = $request->validate(['codigo' => ['required', 'string', 'max:20']], attributes: ['codigo' => 'código']);

        $kiosco = Kiosco::where('codigo_vinculacion_hash', CodigoVinculacion::hash($datos['codigo']))
            ->where('fecha_expiracion_codigo', '>', CarbonImmutable::now('UTC'))
            ->where('activo', true)
            ->with('empresa')
            ->first();

        if (! $kiosco) {
            throw new ErrorNegocio('CODIGO_INVALIDO', 'El código no es válido o ya venció. Genere otro en el panel.', 422);
        }

        $token = Str::random(64);
        $kiosco->update([
            'token_hash' => hash('sha256', $token),
            'codigo_vinculacion_hash' => null,
            'fecha_expiracion_codigo' => null,
            'fecha_vinculacion' => CarbonImmutable::now('UTC'),
        ]);

        return response()->json(['token' => $token, 'kiosco' => $this->datosKiosco($kiosco)], 201);
    }

    public function estado(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->datosKiosco($request->attributes->get('kiosco'))]);
    }

    /** Identifica al empleado por su rostro y registra lo que le toca (entrada, salida o comida). */
    public function checar(Request $request, ServicioEventoAsistencia $eventos): JsonResponse
    {
        /** @var Kiosco $kiosco */
        $kiosco = $request->attributes->get('kiosco');
        $datos = $request->validate([
            'clave_idempotencia' => ['required', 'uuid'],
            'tipo' => ['nullable', Rule::in([...EventoAsistencia::TIPOS, 'comida'])],
            'fotos' => ['required', 'array', 'min:1', 'max:'.config('facial.capturas_maximas')],
            'fotos.*' => ['image', 'mimes:jpeg,png', 'max:4096'],
        ]);

        $imagenes = array_map(fn (UploadedFile $f) => $f->get(), $request->file('fotos'));
        $evento = $eventos->registrarEnKiosco($kiosco, $imagenes, $datos['clave_idempotencia'], $datos['tipo'] ?? null);
        $evento->load('empresa', 'ubicacion', 'empleado');

        return response()->json([
            'data' => EventoAsistenciaResource::make($evento),
            'empleado' => [
                'nombre' => $evento->empleado->nombreCompleto(),
                'numero_empleado' => $evento->empleado->numero_empleado,
            ],
        ], $evento->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * ¿Hay un rostro usable frente a la cámara? Sólo detecta (no identifica ni guarda la foto): el kiosco lo
     * usa para iniciar la checada sin que la persona toque la pantalla, y para guiarla si está lejos.
     */
    public function detectar(Request $request, ProveedorFacial $motor): JsonResponse
    {
        $request->validate(['foto' => ['required', 'image', 'mimes:jpeg,png', 'max:2048']]);

        try {
            $motor->detectar($request->file('foto')->get());
        } catch (ErrorNegocio $error) {
            if (! in_array($error->codigo, self::SIN_ROSTRO_USABLE, true)) {
                throw $error;
            }

            return response()->json(['data' => ['rostro' => false, 'codigo' => $error->codigo, 'mensaje' => $error->getMessage()]]);
        }

        return response()->json(['data' => ['rostro' => true]]);
    }

    private function datosKiosco(Kiosco $kiosco): array
    {
        return [
            'nombre' => $kiosco->nombre,
            'empresa' => $kiosco->empresa->nombre,
            'zona_horaria' => $kiosco->empresa->zona_horaria,
            'capturas' => 3,
        ];
    }
}
