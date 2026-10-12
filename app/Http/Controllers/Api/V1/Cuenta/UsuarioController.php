<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Enums\TipoUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cuenta\SolicitudUsuario;
use App\Http\Resources\UsuarioCuentaResource;
use App\Models\Usuario;
use App\Servicios\ServicioUsuariosCuenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

/**
 * Usuarios administrativos de la cuenta. Los empleados tienen su propio flujo (credenciales masivas, fase 3).
 */
class UsuarioController extends Controller
{
    private const RELACIONES = ['empresas', 'roles', 'ambitos'];

    public function __construct(private readonly ServicioUsuariosCuenta $servicio) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $usuarios = Usuario::query()
            ->where('cuenta_id', $request->user()->cuenta_id)
            ->where('tipo', TipoUsuario::Operativo)
            ->with(self::RELACIONES)
            ->orderByDesc('activo')
            ->orderBy('nombre')
            ->get();

        return UsuarioCuentaResource::collection($usuarios);
    }

    public function store(SolicitudUsuario $request): JsonResponse
    {
        $resultado = $this->servicio->crear(
            $request->user()->cuenta,
            Arr::only($request->validated(), ['nombre', 'correo']),
            $request->validated('accesos'),
        );

        return response()->json([
            'data' => UsuarioCuentaResource::make($resultado['usuario']->load(self::RELACIONES)),
            'contrasena_temporal' => $resultado['contrasena'],
        ], 201);
    }

    public function show(Request $request, Usuario $usuario): UsuarioCuentaResource
    {
        $this->asegurarPropio($request, $usuario);

        return UsuarioCuentaResource::make($usuario->load(self::RELACIONES));
    }

    public function update(SolicitudUsuario $request, Usuario $usuario): UsuarioCuentaResource
    {
        $this->asegurarPropio($request, $usuario);

        $this->servicio->actualizar(
            $usuario,
            Arr::only($request->validated(), ['nombre', 'activo']),
            $request->has('accesos') ? $request->validated('accesos') : null,
        );

        return UsuarioCuentaResource::make($usuario->refresh()->load(self::RELACIONES));
    }

    public function restablecerContrasena(Request $request, Usuario $usuario): JsonResponse
    {
        $this->asegurarPropio($request, $usuario);

        return response()->json(['contrasena_temporal' => $this->servicio->restablecerContrasena($usuario)]);
    }

    /** Sólo usuarios operativos de la misma cuenta; nunca otros administradores ni empleados. */
    private function asegurarPropio(Request $request, Usuario $usuario): void
    {
        abort_unless(
            $usuario->cuenta_id === $request->user()->cuenta_id && $usuario->tipo === TipoUsuario::Operativo,
            404,
        );
    }
}
