<?php

namespace App\Http\Resources;

use App\Models\Empleado;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Empleado */
class EmpleadoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'empresa_id' => $this->empresa_id,
            'numero_empleado' => $this->numero_empleado,
            'clave_externa' => $this->clave_externa,
            'nombre' => $this->nombre,
            'apellido_paterno' => $this->apellido_paterno,
            'apellido_materno' => $this->apellido_materno,
            'nombre_completo' => $this->nombreCompleto(),
            'curp' => $this->curp,
            'rfc' => $this->rfc,
            'nss' => $this->nss,
            'correo' => $this->correo,
            'telefono' => $this->telefono,
            'estatus' => $this->estatus,
            'fecha_alta' => $this->fecha_alta->toDateString(),
            'fecha_baja' => $this->fecha_baja?->toDateString(),
            'motivo_baja' => $this->motivo_baja,
            'codigo_acceso' => $this->whenLoaded('usuario', fn () => $this->usuario?->codigo_acceso),
            'asignacion' => AsignacionResource::make($this->whenLoaded('asignacionVigente')),
            // Quien aprueba sus vacaciones: el de su asignación (excepción) o el de su departamento.
            // Sólo en el expediente (carga el jefe de la asignación): en los listados costaría una consulta por empleado.
            'jefe_directo' => $this->when($this->relationLoaded('asignacionVigente') && $this->asignacionVigente?->relationLoaded('jefe'), function () {
                $jefe = $this->jefeDirecto();

                return $jefe ? [
                    'id' => $jefe->id,
                    'numero_empleado' => $jefe->numero_empleado,
                    'nombre' => $jefe->nombreCompleto(),
                    'origen' => $this->origenJefe(),
                    'tiene_usuario' => (bool) $jefe->usuario?->activo,
                ] : null;
            }),
            'asignaciones' => AsignacionResource::collection($this->whenLoaded('asignaciones')),
            'turno' => AsignacionTurnoResource::make($this->whenLoaded('asignacionTurnoVigente')),
            'movimientos' => $this->whenLoaded('movimientos', fn () => $this->movimientos->map(fn ($movimiento) => [
                'tipo' => $movimiento->tipo,
                'fecha' => $movimiento->fecha->toDateString(),
                'motivo' => $movimiento->motivo,
                'usuario' => $movimiento->usuario?->nombre,
            ])),
        ];
    }
}
