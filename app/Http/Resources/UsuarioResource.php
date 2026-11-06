<?php

namespace App\Http\Resources;

use App\Enums\TipoUsuario;
use App\Models\Usuario;
use App\Support\CatalogoPermisos;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Perfil de sesión: datos del usuario, su cuenta y las empresas a las que tiene acceso con sus permisos.
 *
 * @mixin Usuario
 */
class UsuarioResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $accesoTotal = $this->esAdministradorSistema() || $this->esAdministradorCuenta();
        $soporte = $this->sesionSoporteVigente();

        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'correo' => $this->correo,
            'codigo_acceso' => $this->codigo_acceso,
            'tipo' => $this->tipo,
            'debe_cambiar_contrasena' => $this->debe_cambiar_contrasena,
            'cuenta' => $this->cuenta ? [
                'id' => $this->cuenta->id,
                'nombre' => $this->cuenta->nombre,
                'estatus' => $this->cuenta->estatus,
            ] : null,
            'permisos' => $accesoTotal ? ['*'] : $this->permisosEn(null),
            // Expediente del empleado (sólo usuarios tipo empleado), para la app móvil.
            'empleado' => $this->when($this->tipo === TipoUsuario::Empleado, fn () => $this->empleado ? [
                'id' => $this->empleado->id,
                'empresa_id' => $this->empleado->empresa_id,
                'numero_empleado' => $this->empleado->numero_empleado,
                'nombre_completo' => $this->empleado->nombreCompleto(),
                'departamento' => $this->empleado->asignacionVigente?->departamento?->nombre,
                'puesto' => $this->empleado->asignacionVigente?->puesto?->nombre,
            ] : null),
            // Modo soporte del administrador del sistema: cuenta que consulta y hasta cuándo.
            'soporte' => $soporte ? [
                'cuenta' => ['id' => $soporte->cuenta_id, 'nombre' => $soporte->cuenta?->nombre],
                'motivo' => $soporte->motivo,
                'fecha_vencimiento' => $soporte->fecha_vencimiento->toIso8601String(),
            ] : null,
            // El administrador del sistema sólo ve empresas en modo soporte, y sólo con permisos de consulta.
            'empresas' => $this->esAdministradorSistema() && ! $soporte ? [] : $this->empresasAccesibles()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'clave', 'nombre'])
                ->map(fn ($empresa) => [
                    'id' => $empresa->id,
                    'clave' => $empresa->clave,
                    'nombre' => $empresa->nombre,
                    'permisos' => match (true) {
                        $soporte !== null => CatalogoPermisos::deConsulta(),
                        $accesoTotal => ['*'],
                        default => $this->permisosEn($empresa->id),
                    },
                ]),
        ];
    }
}
