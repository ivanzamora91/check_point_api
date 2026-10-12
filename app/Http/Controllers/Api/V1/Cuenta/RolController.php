<?php

namespace App\Http\Controllers\Api\V1\Cuenta;

use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cuenta\SolicitudRol;
use App\Models\Permiso;
use App\Models\Rol;
use App\Support\CatalogoPermisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Roles disponibles para la cuenta: plantillas del sistema (sólo lectura) y roles propios.
 */
class RolController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $roles = Rol::query()
            ->where(fn ($q) => $q->whereNull('cuenta_id')->orWhere('cuenta_id', $request->user()->cuenta_id))
            ->with('permisos:id,clave')
            ->orderByDesc('es_sistema')
            ->orderBy('nombre')
            ->get();

        return response()->json(['data' => $roles->map(fn (Rol $rol) => $this->formatear($rol))]);
    }

    /** Catálogo de permisos agrupado por módulo, para armar roles. */
    public function permisos(): JsonResponse
    {
        return response()->json(['data' => CatalogoPermisos::PERMISOS]);
    }

    public function store(SolicitudRol $request): JsonResponse
    {
        $rol = DB::transaction(function () use ($request) {
            $rol = Rol::create([
                'cuenta_id' => $request->user()->cuenta_id,
                'clave' => Str::slug($request->validated('nombre'), '_').'_'.Str::lower(Str::random(4)),
                'nombre' => $request->validated('nombre'),
                'descripcion' => $request->validated('descripcion'),
                'es_sistema' => false,
            ]);

            $rol->permisos()->sync(Permiso::whereIn('clave', $request->validated('permisos'))->pluck('id'));

            return $rol;
        });

        return response()->json(['data' => $this->formatear($rol->load('permisos:id,clave'))], 201);
    }

    public function update(SolicitudRol $request, Rol $rol): JsonResponse
    {
        $this->asegurarPropio($request, $rol);

        DB::transaction(function () use ($request, $rol) {
            $rol->update($request->safe()->only(['nombre', 'descripcion']));

            if ($request->has('permisos')) {
                $rol->permisos()->sync(Permiso::whereIn('clave', $request->validated('permisos'))->pluck('id'));
            }
        });

        return response()->json(['data' => $this->formatear($rol->load('permisos:id,clave'))]);
    }

    public function destroy(Request $request, Rol $rol): Response
    {
        $this->asegurarPropio($request, $rol);

        if (DB::table('usuarios_roles')->where('rol_id', $rol->id)->exists()) {
            throw new ErrorNegocio('ROL_EN_USO', 'El rol está asignado a usuarios. Retírelo de ellos antes de eliminarlo.', 422);
        }

        $rol->delete();

        return response()->noContent();
    }

    /** Las plantillas del sistema y los roles de otras cuentas no se modifican. */
    private function asegurarPropio(Request $request, Rol $rol): void
    {
        abort_unless($rol->cuenta_id === $request->user()->cuenta_id, 404);
    }

    private function formatear(Rol $rol): array
    {
        return [
            'id' => $rol->id,
            'clave' => $rol->clave,
            'nombre' => $rol->nombre,
            'descripcion' => $rol->descripcion,
            'es_sistema' => $rol->es_sistema,
            'permisos' => $rol->permisos->pluck('clave')->values(),
        ];
    }
}
