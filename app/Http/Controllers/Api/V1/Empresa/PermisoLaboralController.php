<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Resources\PermisoLaboralResource;
use App\Models\Empresa;
use App\Models\PermisoLaboral;
use App\Models\TipoPermiso;
use App\Servicios\ServicioPermisosLaborales;
use App\Servicios\ServicioVacaciones;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Permisos laborales (vacaciones, incapacidad…) y su catálogo de tipos. */
class PermisoLaboralController extends Controller
{
    use AplicaAmbito;

    public function __construct(
        private readonly ServicioPermisosLaborales $permisos,
        private readonly ServicioVacaciones $vacaciones,
    ) {}

    public function tipos(Empresa $empresa): JsonResponse
    {
        return response()->json(['data' => $this->permisos->tipos($empresa)->map->only(['id', 'clave', 'nombre', 'es_con_goce', 'activo'])]);
    }

    public function guardarTipo(Request $request, Empresa $empresa, ?TipoPermiso $tipo = null): JsonResponse
    {
        $datos = $request->validate([
            'clave' => [$tipo ? 'sometimes' : 'required', 'string', 'max:20',
                Rule::unique('tipos_permisos')->where('empresa_id', $empresa->id)->ignore($tipo?->id)],
            'nombre' => [$tipo ? 'sometimes' : 'required', 'string', 'max:100'],
            'es_con_goce' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        if ($tipo) {
            $tipo->update($datos);
        } else {
            $tipo = $empresa->tiposPermisos()->create($datos);
        }

        return response()->json(['data' => $tipo->only(['id', 'clave', 'nombre', 'es_con_goce', 'activo'])], $tipo->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request, Empresa $empresa): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'estatus' => ['nullable', Rule::in([PermisoLaboral::PENDIENTE, PermisoLaboral::AUTORIZADO, PermisoLaboral::RECHAZADO, PermisoLaboral::CANCELADO])],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'empleado_id' => ['nullable', 'integer'],
        ]);

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        $empleados = $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)->select('id');

        $consulta = $empresa->permisosLaborales()
            ->whereIn('empleado_id', $empleados)
            ->when($datos['empleado_id'] ?? null, fn ($q, $id) => $q->where('empleado_id', $id));

        $pendientes = (clone $consulta)->where('estatus', PermisoLaboral::PENDIENTE)->count();

        $permisos = $consulta
            ->when($datos['estatus'] ?? null, fn ($q, $estatus) => $q->where('estatus', $estatus))
            // Las pendientes se ven siempre; el resto, en el rango (por omisión, de hace un mes a dos meses adelante).
            ->when(($datos['estatus'] ?? null) !== PermisoLaboral::PENDIENTE, fn ($q) => $q->enRango(
                $datos['desde'] ?? $hoy->subMonth()->toDateString(),
                $datos['hasta'] ?? $hoy->addMonths(2)->toDateString(),
            ))
            ->with('empresa', 'empleado', 'tipo', 'solicitante', 'autorizador')
            ->orderByDesc('fecha_inicio')
            ->paginate(50);

        return PermisoLaboralResource::collection($permisos)->additional(['meta' => ['pendientes' => $pendientes]]);
    }

    /** Lo registra Recursos Humanos: queda autorizado de una vez. */
    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'empleado_id' => ['required', 'integer', Rule::exists('empleados', 'id')->where('empresa_id', $empresa->id)->whereNull('fecha_eliminacion')],
            ...self::reglas($empresa),
        ], attributes: self::atributos());

        $empleado = $empresa->empleados()->findOrFail($datos['empleado_id']);
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $this->vacaciones->asegurarFueraDelModulo($empresa, (int) $datos['tipo_permiso_id']);

        $permiso = $this->permisos->registrar($empleado, $datos, $request->user(), autorizado: true);

        return $this->respuesta($permiso, 201);
    }

    public function decidir(Request $request, Empresa $empresa, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $permiso->empleado);
        $datos = $request->validate([
            'decision' => ['required', Rule::in(['autorizar', 'rechazar'])],
            'comentario' => ['nullable', 'required_if:decision,rechazar', 'string', 'max:255'],
        ], attributes: ['decision' => 'decisión']);
        $this->vacaciones->asegurarFueraDelModulo($empresa, $permiso->tipo_permiso_id);

        $this->permisos->decidir($permiso, $datos['decision'] === 'autorizar', $datos['comentario'] ?? null, $request->user());

        return $this->respuesta($permiso);
    }

    public function cancelar(Request $request, Empresa $empresa, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $permiso->empleado);
        $datos = $request->validate(['comentario' => ['required', 'string', 'max:255']]);

        // Vacaciones del módulo: al cancelar también regresan los días al saldo.
        $this->vacaciones->activa($empresa) && $this->vacaciones->esVacaciones($permiso)
            ? $this->vacaciones->cancelar($permiso, $datos['comentario'], $request->user())
            : $this->permisos->cancelar($permiso, $datos['comentario'], $request->user());

        return $this->respuesta($permiso);
    }

    /** Reglas comunes con la solicitud del propio empleado. */
    public static function reglas(Empresa $empresa): array
    {
        return [
            'tipo_permiso_id' => ['required', 'integer', Rule::exists('tipos_permisos', 'id')->where('empresa_id', $empresa->id)->where('activo', true)],
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio'],
            'motivo' => ['nullable', 'string', 'max:255'],
        ];
    }

    public static function atributos(): array
    {
        return ['tipo_permiso_id' => 'tipo de permiso', 'fecha_inicio' => 'fecha de inicio', 'fecha_fin' => 'fecha de fin', 'empleado_id' => 'empleado'];
    }

    private function respuesta(PermisoLaboral $permiso, int $estado = 200): JsonResponse
    {
        return PermisoLaboralResource::make($permiso->load('empresa', 'empleado', 'tipo', 'solicitante', 'autorizador'))
            ->response()
            ->setStatusCode($estado);
    }
}
