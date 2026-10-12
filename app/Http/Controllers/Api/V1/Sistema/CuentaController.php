<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sistema\SolicitudActualizarCuenta;
use App\Http\Requests\Sistema\SolicitudCrearCuenta;
use App\Http\Resources\CuentaResource;
use App\Http\Resources\PlanResource;
use App\Models\Cuenta;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CuentaController extends Controller
{
    public function __construct(private readonly ServicioSuscripcion $suscripciones) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estatus' => ['nullable', 'in:activa,en_gracia,suspendida,cancelada'],
            'vence_en_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $cuentas = Cuenta::query()
            ->with('ultimaSuscripcion.plan')
            ->withCount('empresas')
            ->when($request->input('buscar'), fn ($q, $texto) => $q->where(fn ($q) => $q
                ->where('nombre', 'like', "%{$texto}%")
                ->orWhere('razon_social', 'like', "%{$texto}%")
                ->orWhere('rfc', 'like', "%{$texto}%")
                ->orWhere('correo_contacto', 'like', "%{$texto}%")))
            ->when($request->input('estatus'), fn ($q, $estatus) => $q->where('estatus', $estatus))
            ->when($request->filled('vence_en_dias'), fn ($q) => $q
                ->whereIn('estatus', ['activa', 'en_gracia'])
                ->whereHas('ultimaSuscripcion', fn ($q) => $q->whereDate(
                    'fecha_vencimiento',
                    '<=',
                    $this->suscripciones->hoy()->addDays((int) $request->input('vence_en_dias'))->toDateString(),
                )))
            ->orderBy('nombre')
            ->paginate(20);

        return CuentaResource::collection($cuentas);
    }

    public function store(SolicitudCrearCuenta $request): JsonResponse
    {
        $resultado = $this->suscripciones->crearCuenta(
            $request->validated('cuenta'),
            $request->validated('administrador'),
            $request->validated('suscripcion'),
            $request->user(),
        );

        $cuenta = $resultado['cuenta']->load('ultimaSuscripcion.plan');

        return response()->json([
            'data' => CuentaResource::make($cuenta),
            'administrador' => $resultado['administrador']->only(['id', 'nombre', 'correo']),
            // Sólo se muestra esta vez; el administrador debe cambiarla al ingresar.
            'contrasena_temporal' => $resultado['contrasena'],
        ], 201);
    }

    public function show(Cuenta $cuenta): JsonResponse
    {
        $cuenta->load([
            'ultimaSuscripcion.plan',
            'suscripciones' => fn ($q) => $q->with('plan', 'registrador')->latest('fecha_inicio'),
            'administradores',
            'empresas' => fn ($q) => $q->orderBy('nombre'),
        ]);

        $plan = $this->suscripciones->planVigente($cuenta);

        return response()->json([
            'data' => CuentaResource::make($cuenta),
            'plan_vigente' => $plan ? PlanResource::make($plan) : null,
            'uso' => $this->suscripciones->uso($cuenta),
        ]);
    }

    public function update(SolicitudActualizarCuenta $request, Cuenta $cuenta): CuentaResource
    {
        $cuenta->update($request->validated());

        return CuentaResource::make($cuenta->load('ultimaSuscripcion.plan'));
    }
}
