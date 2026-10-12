<?php

namespace App\Http\Resources;

use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Usuario administrativo con sus accesos agrupados por empresa.
 *
 * @mixin Usuario
 */
class UsuarioCuentaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'correo' => $this->correo,
            'activo' => $this->activo,
            'debe_cambiar_contrasena' => $this->debe_cambiar_contrasena,
            'ultimo_acceso' => $this->ultimo_acceso?->toIso8601String(),
            'accesos' => $this->whenLoaded('empresas', fn () => $this->empresas->map(fn ($empresa) => [
                'empresa' => $empresa->only(['id', 'clave', 'nombre']),
                'roles' => $this->roles
                    ->filter(fn ($rol) => $rol->pivot->empresa_id === $empresa->id)
                    ->map(fn ($rol) => $rol->only(['id', 'nombre']))
                    ->values(),
                'division_ids' => $this->ambitos
                    ->where('empresa_id', $empresa->id)->where('tipo', UsuarioAmbito::DIVISION)->pluck('referencia_id')->values(),
                'departamento_ids' => $this->ambitos
                    ->where('empresa_id', $empresa->id)->where('tipo', UsuarioAmbito::DEPARTAMENTO)->pluck('referencia_id')->values(),
            ])->values()),
        ];
    }
}
