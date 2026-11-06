<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudPolitica;
use App\Http\Resources\PoliticaResource;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\PoliticaAsistencia;
use App\Models\Puesto;
use App\Servicios\ResolvedorPoliticaAsistencia;
use App\Servicios\ServicioPoliticas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class PoliticaController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioPoliticas $politicas) {}

    /** Política de la empresa y excepciones por departamento, puesto y empleado. */
    public function index(Empresa $empresa): JsonResponse
    {
        $this->politicas->politicaEmpresa($empresa);

        $politicas = $empresa->politicas()
            ->where('activo', true)
            ->with('empresa', 'versiones.ubicaciones', 'versiones.creador')
            ->get()
            // Las excepciones terminadas ya no se listan (su historial sigue en la base).
            ->filter(fn ($p) => $p->nivel === PoliticaAsistencia::EMPRESA || $this->politicas->sigueVigente($p))
            ->sortBy(fn ($p) => array_search($p->nivel, array_reverse(PoliticaAsistencia::PRIORIDAD), true))
            ->values();

        $this->nombrarReferencias($politicas);

        return response()->json(['data' => PoliticaResource::collection($politicas)]);
    }

    public function store(SolicitudPolitica $request, Empresa $empresa): JsonResponse
    {
        $politica = $this->politicas->crearExcepcion(
            $empresa,
            $request->validated('nivel'),
            $request->integer('referencia_id'),
            $request->validated(),
            $request->user(),
        );

        return $this->respuesta($politica, 201);
    }

    /** Nueva versión (o corrección de la programada para la misma fecha). */
    public function update(SolicitudPolitica $request, Empresa $empresa, PoliticaAsistencia $politica): JsonResponse
    {
        $this->politicas->nuevaVersion($politica, $request->validated(), $request->user());

        return $this->respuesta($politica);
    }

    /** Termina una excepción desde hoy (o la fecha indicada): el nivel vuelve a heredar. */
    public function destroy(Request $request, Empresa $empresa, PoliticaAsistencia $politica): Response
    {
        $request->validate(['fecha' => ['nullable', 'date']]);

        $this->politicas->finalizar($politica, $request->input('fecha'));

        return response()->noContent();
    }

    /** Descarta el cambio programado que aún no empieza; la versión anterior sigue rigiendo. */
    public function cancelarProgramada(Empresa $empresa, PoliticaAsistencia $politica): JsonResponse
    {
        $this->politicas->cancelarProgramada($politica);

        return $politica->exists
            ? $this->respuesta($politica->refresh())
            : response()->json(['data' => null]);
    }

    /** Reglas que aplican a un empleado en una fecha y de qué nivel viene cada una. */
    public function efectiva(Request $request, Empresa $empresa, Empleado $empleado, ResolvedorPoliticaAsistencia $resolvedor): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $request->validate(['fecha' => ['nullable', 'date']]);

        return response()->json(['data' => $resolvedor->resolver($empleado, $request->input('fecha'))->toArray()]);
    }

    private function respuesta(PoliticaAsistencia $politica, int $estado = 200): JsonResponse
    {
        $politica->load('empresa', 'versiones.ubicaciones', 'versiones.creador');
        $this->nombrarReferencias(collect([$politica]));

        return response()->json(['data' => PoliticaResource::make($politica)], $estado);
    }

    private function nombrarReferencias(Collection $politicas): void
    {
        $nombres = [
            PoliticaAsistencia::DEPARTAMENTO => Departamento::whereIn('id', $politicas->where('nivel', 'departamento')->pluck('referencia_id'))->pluck('nombre', 'id'),
            PoliticaAsistencia::PUESTO => Puesto::whereIn('id', $politicas->where('nivel', 'puesto')->pluck('referencia_id'))->pluck('nombre', 'id'),
            PoliticaAsistencia::EMPLEADO => Empleado::whereIn('id', $politicas->where('nivel', 'empleado')->pluck('referencia_id'))->get()
                ->mapWithKeys(fn ($e) => [$e->id => "{$e->numero_empleado} · {$e->nombreCompleto()}"]),
        ];

        foreach ($politicas as $politica) {
            $politica->setAttribute('referencia_nombre', $politica->nivel === PoliticaAsistencia::EMPRESA
                ? $politica->empresa->nombre
                : ($nombres[$politica->nivel][$politica->referencia_id] ?? null));
        }
    }
}
