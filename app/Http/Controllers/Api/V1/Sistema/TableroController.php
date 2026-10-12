<?php

namespace App\Http\Controllers\Api\V1\Sistema;

use App\Enums\TipoUsuario;
use App\Http\Controllers\Controller;
use App\Http\Resources\CuentaResource;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Usuario;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Http\JsonResponse;

class TableroController extends Controller
{
    public function __invoke(ServicioSuscripcion $suscripciones): JsonResponse
    {
        $limite = $suscripciones->hoy()->addDays(30)->toDateString();

        $porVencer = Cuenta::query()
            ->whereIn('estatus', ['activa', 'en_gracia'])
            ->whereHas('ultimaSuscripcion', fn ($q) => $q->whereDate('fecha_vencimiento', '<=', $limite))
            ->with('ultimaSuscripcion.plan')
            ->withCount('empresas')
            ->get()
            ->sortBy(fn ($cuenta) => $cuenta->ultimaSuscripcion->fecha_vencimiento)
            ->values();

        return response()->json([
            'cuentas_por_estatus' => Cuenta::query()
                ->selectRaw('estatus, COUNT(*) as total')
                ->groupBy('estatus')
                ->pluck('total', 'estatus'),
            'empresas' => Empresa::count(),
            'usuarios' => Usuario::where('tipo', '!=', TipoUsuario::Sistema)->count(),
            'por_vencer' => CuentaResource::collection($porVencer),
        ]);
    }
}
