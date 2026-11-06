<?php

namespace App\Http\Controllers\Api\V1\Empresa;

use App\Exceptions\ErrorNegocio;
use App\Exports\PlantillaVacaciones;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\SolicitudImportacion;
use App\Http\Resources\SolicitudVacacionesResource;
use App\Imports\LecturaEmpleados;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Models\PeriodoVacaciones;
use App\Models\PermisoLaboral;
use App\Models\PoliticaVacaciones;
use App\Servicios\ServicioCargaVacaciones;
use App\Servicios\ServicioVacaciones;
use App\Servicios\ServicioVacacionesMicrosip;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Vacaciones para Recursos Humanos (plan, sección 14): política, saldos, carga inicial, ajustes,
 * solicitudes (bandeja, registrar, aprobar, rechazar, cancelar). Siempre dentro del ámbito del usuario.
 */
class VacacionesController extends Controller
{
    use AplicaAmbito;

    public function __construct(private readonly ServicioVacaciones $vacaciones) {}

    // ── Política ─────────────────────────────────────────────────────────────

    public function politica(Empresa $empresa): JsonResponse
    {
        return response()->json(['data' => $this->datosPolitica($this->vacaciones->politica($empresa))]);
    }

    public function guardarPolitica(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'activo' => ['required', 'boolean'],
            'tabla_dias' => ['required', 'array', 'min:1', 'max:30'],
            'tabla_dias.*.desde' => ['required', 'integer', 'min:1', 'max:80'],
            'tabla_dias.*.hasta' => ['required', 'integer', 'min:1', 'max:80'],
            'tabla_dias.*.dias' => ['required', 'integer', 'min:0', 'max:60'],
            'meses_caducidad' => ['nullable', 'integer', 'min:1', 'max:120'],
            'dias_anticipacion' => ['nullable', 'integer', 'min:0', 'max:180'],
            'dias_maximo_solicitud' => ['nullable', 'integer', 'min:1', 'max:60'],
            'pasos' => ['required', 'array', 'min:1'],
            'pasos.*' => ['distinct', Rule::in(PoliticaVacaciones::PASOS)],
            'envio_microsip' => ['sometimes', Rule::in(PoliticaVacaciones::ENVIOS_MICROSIP)],
            'fecha_corte' => ['nullable', 'date_format:Y-m-d'],
        ], attributes: ['tabla_dias' => 'tabla de días', 'pasos' => 'pasos de aprobación', 'fecha_corte' => 'fecha de corte']);

        $tabla = collect($datos['tabla_dias'])->sortBy('desde')->values();
        foreach ($tabla as $i => $rango) {
            $esperado = $i === 0 ? 1 : $tabla[$i - 1]['hasta'] + 1;
            if ($rango['desde'] !== $esperado || $rango['hasta'] < $rango['desde']) {
                throw new ErrorNegocio('TABLA_INVALIDA', 'La tabla de días debe empezar en el año 1 y sus rangos ir seguidos, sin huecos ni traslapes.', 422);
            }
        }

        $politica = PoliticaVacaciones::updateOrCreate(['empresa_id' => $empresa->id], [
            'activo' => $datos['activo'],
            'tabla_dia' => $tabla->all(),
            'mes_caducidad' => $datos['meses_caducidad'] ?? null,
            'dia_anticipacion' => $datos['dias_anticipacion'] ?? 0,
            'dia_maximo_solicitud' => $datos['dias_maximo_solicitud'] ?? null,
            'paso' => array_values($datos['pasos']),
            'envio_microsip' => $datos['envio_microsip'] ?? 'prenomina',
            // Sin fecha de corte se toma hoy: los aniversarios anteriores vienen de la carga inicial.
            'fecha_corte' => $datos['fecha_corte'] ?? CarbonImmutable::now($empresa->zona_horaria)->toDateString(),
        ]);

        if ($politica->activo) {
            $this->generarPeriodos($empresa, $politica);
        }

        return response()->json(['data' => $this->datosPolitica($politica)]);
    }

    // ── Saldos ───────────────────────────────────────────────────────────────

    /** Saldo de cada empleado en alta del ámbito. */
    public function saldos(Request $request, Empresa $empresa): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $empleados = $this->filtrarPorAmbito($empresa->empleados()->enAlta()->getQuery(), $request, $empresa)
            ->with('asignacionVigente.departamento:id,nombre')
            ->orderByRaw('cast(numero_empleado as unsigned)')
            ->get();

        return response()->json(['data' => $empleados->map(function (Empleado $e) {
            $saldo = $this->vacaciones->saldo($e);

            return [
                'empleado' => ['id' => $e->id, 'numero_empleado' => $e->numero_empleado, 'nombre' => $e->nombreCompleto(), 'departamento' => $e->asignacionVigente?->departamento?->nombre, 'fecha_alta' => $e->fecha_alta->toDateString()],
                'otorgado' => $saldo['otorgado'],
                'tomado' => $saldo['tomado'],
                'comprometido' => $saldo['comprometido'],
                'disponible' => $saldo['disponible'],
                'periodos' => count($saldo['periodos']),
            ];
        })->values()]);
    }

    /** Detalle de un empleado: aniversarios, ajustes y solicitudes. */
    public function empleado(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $solicitudes = $this->consultaSolicitudes($empresa)->where('empleado_id', $empleado->id)->latest('fecha_inicio')->limit(50)->get();

        return response()->json([
            'data' => [
                'saldo' => $this->vacaciones->saldo($empleado),
                'ajustes' => $empleado->periodosVacaciones()->with('ajustes.usuario:id,nombre')->get()
                    ->flatMap(fn (PeriodoVacaciones $p) => $p->ajustes->map(fn ($a) => [
                        'aniversario' => $p->aniversario, 'dias' => $a->dia, 'motivo' => $a->motivo, 'usuario' => $a->usuario?->nombre,
                        'fecha' => $a->fecha_creacion?->toIso8601String(),
                    ]))->values(),
                'solicitudes' => $this->recursos($solicitudes, $request),
            ],
        ]);
    }

    public function ajustar(Request $request, Empresa $empresa, Empleado $empleado): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $datos = $request->validate([
            'periodo_id' => ['required', 'integer'],
            'dias' => ['required', 'numeric', 'between:-60,60'],
            'motivo' => ['required', 'string', 'max:255'],
        ]);
        $periodo = $empleado->periodosVacaciones()->findOrFail($datos['periodo_id']);

        $this->vacaciones->ajustar($periodo, (float) $datos['dias'], $datos['motivo'], $request->user());

        return response()->json(['data' => $this->vacaciones->saldo($empleado)], 201);
    }

    /** Captura manual de un aniversario (carga inicial de un empleado). */
    public function guardarPeriodo(Request $request, Empresa $empresa, Empleado $empleado, ServicioCargaVacaciones $carga): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $this->asegurarEnAmbito($request, $empresa, $empleado);
        $datos = $request->validate([
            'aniversario' => ['required', 'integer', 'min:1', 'max:60'],
            'dias_otorgados' => ['required', 'numeric', 'min:0', 'max:366'],
            'dias_tomados' => ['nullable', 'numeric', 'min:0'],
            'fecha_caducidad' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $resultado = $carga->cargar($empresa, [[
            'numero_empleado' => $empleado->numero_empleado,
            'aniversario' => $datos['aniversario'],
            'dias_otorgados' => $datos['dias_otorgados'],
            'dias_tomados' => $datos['dias_tomados'] ?? 0,
            'fecha_caducidad' => $datos['fecha_caducidad'] ?? null,
        ]], soloValidar: false);
        if ($resultado['errores'] !== []) {
            throw new ErrorNegocio('PERIODO_INVALIDO', $resultado['errores'][0]['mensaje'], 422);
        }

        return response()->json(['data' => $this->vacaciones->saldo($empleado)], 201);
    }

    public function plantilla(Empresa $empresa): BinaryFileResponse
    {
        return Excel::download(new PlantillaVacaciones, "saldos_vacaciones_{$empresa->clave}.xlsx");
    }

    /** Carga inicial por Excel: con solo_validar=1 sólo revisa; sin él, carga si no hay errores (todo o nada). */
    public function cargar(SolicitudImportacion $request, Empresa $empresa, ServicioCargaVacaciones $carga): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $hojas = Excel::toArray(new LecturaEmpleados, $request->file('archivo'));
        $resultado = $carga->cargar($empresa, $hojas[0] ?? [], $request->boolean('solo_validar'));

        return response()->json($resultado, $resultado['errores'] === [] ? 200 : 422);
    }

    // ── Solicitudes ──────────────────────────────────────────────────────────

    /** Solicitudes del ámbito. Con por_resolver=1, sólo las que este usuario puede aprobar ahora (su bandeja). */
    public function solicitudes(Request $request, Empresa $empresa): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $datos = $request->validate([
            'estatus' => ['nullable', Rule::in([PermisoLaboral::PENDIENTE, PermisoLaboral::AUTORIZADO, PermisoLaboral::RECHAZADO, PermisoLaboral::CANCELADO, 'todas'])],
            'por_resolver' => ['sometimes', 'boolean'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $solicitudes = $this->consultaSolicitudes($empresa)
            ->whereIn('empleado_id', $this->filtrarPorAmbito($empresa->empleados()->getQuery(), $request, $empresa)->select('id'))
            ->when($request->boolean('por_resolver'), fn ($q) => $q->where('estatus', PermisoLaboral::PENDIENTE))
            ->when(! $request->boolean('por_resolver') && ($datos['estatus'] ?? 'todas') !== 'todas', fn ($q) => $q->where('estatus', $datos['estatus']))
            ->when($datos['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha_fin', '>=', $d))
            ->when($datos['hasta'] ?? null, fn ($q, $h) => $q->whereDate('fecha_inicio', '<=', $h))
            ->orderBy('fecha_inicio')
            ->limit(300)
            ->get();

        $recursos = $this->recursos($solicitudes, $request);
        if ($request->boolean('por_resolver')) {
            $recursos = $recursos->filter(fn ($r) => $r->resource->getAttribute('puede_resolver'))->values();
        }

        return response()->json(['data' => $recursos]);
    }

    /** RH registra vacaciones de un empleado: con autorizada=1 quedan aprobadas sin pasar por los pasos. */
    public function registrar(Request $request, Empresa $empresa): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $datos = $request->validate([
            'empleado_id' => ['required', 'integer'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'motivo' => ['nullable', 'string', 'max:255'],
            'autorizada' => ['sometimes', 'boolean'],
        ]);
        $empleado = $empresa->empleados()->enAlta()->findOrFail($datos['empleado_id']);
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        $permiso = $this->vacaciones->solicitar($empleado, $datos['fecha_inicio'], $datos['fecha_fin'], $datos['motivo'] ?? null,
            $request->user(), porRh: true, autorizada: $request->boolean('autorizada'));

        return $this->respuesta($permiso, $request, 201);
    }

    public function aprobar(Request $request, Empresa $empresa, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $permiso->empleado);
        $datos = $request->validate(['comentario' => ['nullable', 'string', 'max:255']]);

        return $this->respuesta($this->vacaciones->aprobar($permiso, $request->user(), $datos['comentario'] ?? null), $request);
    }

    public function rechazar(Request $request, Empresa $empresa, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $permiso->empleado);
        $datos = $request->validate(['comentario' => ['required', 'string', 'max:255']]);

        return $this->respuesta($this->vacaciones->rechazar($permiso, $request->user(), $datos['comentario']), $request);
    }

    public function cancelar(Request $request, Empresa $empresa, PermisoLaboral $permiso): JsonResponse
    {
        $this->asegurarEnAmbito($request, $empresa, $permiso->empleado);
        abort_unless($this->vacaciones->esVacaciones($permiso), 404);
        $datos = $request->validate(['comentario' => ['required', 'string', 'max:255']]);

        return $this->respuesta($this->vacaciones->cancelar($permiso, $datos['comentario'], $request->user()), $request);
    }

    /** Días hábiles y saldo antes de solicitar. */
    public function dias(Request $request, Empresa $empresa): JsonResponse
    {
        $datos = $request->validate([
            'empleado_id' => ['required', 'integer'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
        ]);
        $empleado = $empresa->empleados()->findOrFail($datos['empleado_id']);
        $this->asegurarEnAmbito($request, $empresa, $empleado);

        return response()->json(['data' => [
            'dias' => $this->vacaciones->diasHabiles($empleado, $datos['fecha_inicio'], $datos['fecha_fin']),
            'disponible' => $this->vacaciones->saldo($empleado)['disponible'],
        ]]);
    }

    // ── Microsip (plan, sección 14.6) ─────────────────────────────────────────

    /** Vacaciones por registrar, por quitar o con error en Microsip. */
    public function pendientesMicrosip(Request $request, Empresa $empresa, ServicioVacacionesMicrosip $microsip): JsonResponse
    {
        $this->asegurarActiva($empresa);

        return response()->json(['data' => $this->recursos($microsip->pendientes($empresa)->load('solicitante', 'aprobaciones.aprobador', 'aprobaciones.resolutor'), $request)]);
    }

    /** Orden para el agente con lo pendiente (o sólo los ids indicados); el código se pasa al agente de la PC de RH. */
    public function registrarEnMicrosip(Request $request, Empresa $empresa, ServicioVacacionesMicrosip $microsip): JsonResponse
    {
        $this->asegurarActiva($empresa);
        $datos = $request->validate(['ids' => ['sometimes', 'array'], 'ids.*' => ['integer']]);

        [$orden, $codigo, $cantidad] = $microsip->crearOrden($empresa, $datos['ids'] ?? null, $request->user());

        return response()->json(['data' => ['id' => $orden->id, 'cantidad' => $cantidad], 'codigo' => $codigo], 201);
    }

    /** Carga inicial del saldo desde Microsip: orden para que el agente lea los aniversarios. */
    public function leerSaldosMicrosip(Request $request, Empresa $empresa, ServicioVacacionesMicrosip $microsip): JsonResponse
    {
        $this->asegurarActiva($empresa);
        [$orden, $codigo] = $microsip->crearOrdenSaldos($empresa, $request->user());

        return response()->json(['data' => ['id' => $orden->id], 'codigo' => $codigo], 201);
    }

    public function revisarSaldosMicrosip(Empresa $empresa, OrdenMicrosip $orden, ServicioVacacionesMicrosip $microsip): JsonResponse
    {
        return response()->json(['data' => ['id' => $orden->id, ...$microsip->revisarSaldos($orden->setRelation('empresa', $empresa))]]);
    }

    public function aplicarSaldosMicrosip(Request $request, Empresa $empresa, OrdenMicrosip $orden, ServicioVacacionesMicrosip $microsip): JsonResponse
    {
        $resumen = $microsip->aplicarSaldos($orden->setRelation('empresa', $empresa), $request->user());
        $this->generarPeriodos($empresa, $this->vacaciones->politica($empresa));

        return response()->json(['data' => ['id' => $orden->id, 'resumen' => $resumen]]);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    private function asegurarActiva(Empresa $empresa): void
    {
        if (! $this->vacaciones->activa($empresa)) {
            throw new ErrorNegocio('VACACIONES_INACTIVAS', 'Active el control de vacaciones en Configuración → Vacaciones.', 422);
        }
    }

    private function consultaSolicitudes(Empresa $empresa)
    {
        return $empresa->permisosLaborales()
            ->whereHas('tipo', fn ($q) => $q->where('clave', 'VAC'))
            ->with('empresa', 'tipo', 'solicitante', 'empleado.asignacionVigente.departamento', 'empleado.asignacionVigente.jefe', 'aprobaciones.aprobador', 'aprobaciones.resolutor');
    }

    private function recursos($solicitudes, Request $request)
    {
        return $solicitudes->map(function (PermisoLaboral $p) use ($request) {
            $p->setAttribute('puede_resolver', $this->vacaciones->puedeResolver($p, $request->user()));

            return SolicitudVacacionesResource::make($p);
        })->values();
    }

    private function respuesta(PermisoLaboral $permiso, Request $request, int $estado = 200): JsonResponse
    {
        $permiso = $this->consultaSolicitudes($permiso->empresa)->findOrFail($permiso->id);
        $permiso->setAttribute('puede_resolver', $this->vacaciones->puedeResolver($permiso, $request->user()));

        return SolicitudVacacionesResource::make($permiso)->response()->setStatusCode($estado);
    }

    private function generarPeriodos(Empresa $empresa, PoliticaVacaciones $politica): void
    {
        $empresa->empleados()->enAlta()->each(fn (Empleado $e) => $this->vacaciones->generarPeriodos($e, $politica));
    }

    private function datosPolitica(PoliticaVacaciones $p): array
    {
        return [
            'activo' => $p->activo,
            'tabla_dias' => $p->tabla_dia,
            'meses_caducidad' => $p->mes_caducidad,
            'dias_anticipacion' => $p->dia_anticipacion,
            'dias_maximo_solicitud' => $p->dia_maximo_solicitud,
            'pasos' => $p->paso,
            'envio_microsip' => $p->envio_microsip,
            'fecha_corte' => $p->fecha_corte?->toDateString(),
            'tabla_lft' => PoliticaVacaciones::TABLA_LFT,
        ];
    }
}
