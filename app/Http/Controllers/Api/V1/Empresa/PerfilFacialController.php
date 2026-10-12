<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\VerificacionFacial;
use App\Servicios\ServicioReconocimientoFacial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/** Registro del rostro de un empleado (con su consentimiento), su consulta y su revocación. */
class PerfilFacialController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioReconocimientoFacial $facial) {}

    /** Estado del registro y últimos intentos de verificación. */
    public function show(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $zona = $empresa->zona_horaria;

        $perfil = $empleado->perfilFacial()->with('registrador')->first();
        $intentos = VerificacionFacial::where('empleado_id', $empleado->id)->with('kiosco')->latest('id')->limit(10)->get();

        return response()->json(['data' => [
            'perfil' => $perfil ? [
                'id' => $perfil->id,
                'muestra' => $perfil->muestra,
                'calidad' => $perfil->calidad,
                'version_aviso' => $perfil->version_aviso,
                'fecha_consentimiento' => $perfil->fecha_consentimiento->setTimezone($zona)->toIso8601String(),
                'registrado_por' => $perfil->registrador?->nombre,
            ] : null,
            'verificaciones' => $intentos->map(fn (VerificacionFacial $v) => [
                'id' => $v->id,
                'fecha' => $v->fecha_creacion->toImmutable()->setTimezone($zona)->toIso8601String(),
                'contexto' => $v->contexto,
                'kiosco' => $v->kiosco?->nombre,
                'resultado' => $v->resultado,
                'puntaje' => $v->puntaje_coincidencia,
            ]),
            'version_aviso' => config('facial.version_aviso'),
        ]]);
    }

    public function store(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        abort_unless($empleado->estaEnAlta(), 422, 'El empleado está dado de baja.');

        $request->validate([
            'fotos' => ['required', 'array', 'min:'.config('facial.capturas_minimas'), 'max:'.config('facial.capturas_maximas')],
            'fotos.*' => ['image', 'mimes:jpeg,png', 'max:4096'],
            'acepta_aviso' => ['accepted'],
        ], ['acepta_aviso.accepted' => 'El empleado debe aceptar el aviso de privacidad para registrar su rostro.']);

        $perfil = $this->facial->registrar(
            $empleado,
            array_map(fn (UploadedFile $f) => $f->get(), $request->file('fotos')),
            $request->user(),
        );

        return response()->json(['data' => ['id' => $perfil->id, 'muestra' => $perfil->muestra, 'calidad' => $perfil->calidad]], 201);
    }

    /** Revoca el registro y borra la plantilla. */
    public function destroy(Request $request, Empresa $empresa, Empleado $empleado): Response
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:255']]);

        $perfil = $empleado->perfilFacial()->first() ?? abort(404);
        $this->facial->revocar($perfil, $datos['motivo'], $request->user());

        return response()->noContent();
    }
}
