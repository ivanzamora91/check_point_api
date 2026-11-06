<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\PermisoLaboral;
use App\Models\TipoPermiso;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Permisos por días (vacaciones, incapacidad…). Los registra Recursos Humanos ya autorizados o los solicita
 * el empleado; sólo los autorizados evitan la falta, y cada cambio recalcula los días que cubren.
 */
class ServicioPermisosLaborales
{
    public function __construct(private readonly ServicioCalculoAsistencia $calculo) {}

    /** @return Collection<int, TipoPermiso> */
    public function tipos(Empresa $empresa): Collection
    {
        if (! $empresa->tiposPermisos()->exists()) {
            foreach (TipoPermiso::INICIALES as $tipo) {
                $empresa->tiposPermisos()->create($tipo);
            }
        }

        return $empresa->tiposPermisos()->orderByDesc('activo')->orderBy('nombre')->get();
    }

    /**
     * @param  array{tipo_permiso_id: int, fecha_inicio: string, fecha_fin: string, motivo?: ?string}  $datos
     */
    public function registrar(Empleado $empleado, array $datos, Usuario $usuario, bool $autorizado): PermisoLaboral
    {
        if ($datos['fecha_inicio'] < $empleado->fecha_alta->toDateString()
            || ($empleado->fecha_baja && $datos['fecha_fin'] > $empleado->fecha_baja->toDateString())) {
            throw new ErrorNegocio('EMPLEADO_INACTIVO', 'El empleado no estaba dado de alta en todas esas fechas.', 422);
        }

        $permiso = DB::transaction(function () use ($empleado, $datos, $usuario, $autorizado) {
            Empleado::whereKey($empleado->id)->lockForUpdate()->first();

            $traslape = $empleado->permisosLaborales()
                ->whereIn('estatus', [PermisoLaboral::PENDIENTE, PermisoLaboral::AUTORIZADO])
                ->enRango($datos['fecha_inicio'], $datos['fecha_fin'])
                ->first();

            if ($traslape) {
                throw new ErrorNegocio('PERMISO_TRASLAPADO', sprintf(
                    'Ya tiene un permiso %s del %s al %s.',
                    $traslape->estatus === PermisoLaboral::AUTORIZADO ? 'autorizado' : 'pendiente',
                    $traslape->fecha_inicio->format('d/m/Y'),
                    $traslape->fecha_fin->format('d/m/Y'),
                ), 422);
            }

            return PermisoLaboral::create([
                'empresa_id' => $empleado->empresa_id,
                'empleado_id' => $empleado->id,
                'tipo_permiso_id' => $datos['tipo_permiso_id'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_fin' => $datos['fecha_fin'],
                'motivo' => $datos['motivo'] ?? null,
                'estatus' => $autorizado ? PermisoLaboral::AUTORIZADO : PermisoLaboral::PENDIENTE,
                'solicitado_por' => $usuario->id,
                'autorizado_por' => $autorizado ? $usuario->id : null,
                'fecha_autorizacion' => $autorizado ? CarbonImmutable::now('UTC') : null,
            ]);
        });

        if ($autorizado) {
            $this->recalcular($permiso);
        }

        return $permiso;
    }

    public function decidir(PermisoLaboral $permiso, bool $autorizar, ?string $comentario, Usuario $usuario): PermisoLaboral
    {
        if ($permiso->estatus !== PermisoLaboral::PENDIENTE) {
            throw new ErrorNegocio('PERMISO_NO_PENDIENTE', 'El permiso ya no está pendiente.', 422);
        }

        $permiso->update([
            'estatus' => $autorizar ? PermisoLaboral::AUTORIZADO : PermisoLaboral::RECHAZADO,
            'autorizado_por' => $usuario->id,
            'fecha_autorizacion' => CarbonImmutable::now('UTC'),
            'comentario' => $comentario,
        ]);

        if ($autorizar) {
            $this->recalcular($permiso);
        }

        return $permiso;
    }

    public function cancelar(PermisoLaboral $permiso, string $comentario, Usuario $usuario): PermisoLaboral
    {
        if (! in_array($permiso->estatus, [PermisoLaboral::PENDIENTE, PermisoLaboral::AUTORIZADO], true)) {
            throw new ErrorNegocio('PERMISO_NO_CANCELABLE', 'Sólo se cancelan permisos pendientes o autorizados.', 422);
        }

        $estaba = $permiso->estatus;
        $permiso->update(['estatus' => PermisoLaboral::CANCELADO, 'comentario' => $comentario, 'autorizado_por' => $usuario->id]);

        if ($estaba === PermisoLaboral::AUTORIZADO) {
            $this->recalcular($permiso);
        }

        return $permiso;
    }

    /** El propio empleado retira su solicitud mientras nadie la revisa (lo autorizado sólo lo cancela RH). */
    public function retirar(PermisoLaboral $permiso): PermisoLaboral
    {
        if ($permiso->estatus !== PermisoLaboral::PENDIENTE) {
            throw new ErrorNegocio('PERMISO_NO_PENDIENTE', 'Sólo se retiran solicitudes que nadie ha revisado.', 422);
        }

        $permiso->update(['estatus' => PermisoLaboral::CANCELADO, 'comentario' => 'Retirado por el empleado.']);

        return $permiso;
    }

    private function recalcular(PermisoLaboral $permiso): void
    {
        $this->calculo->recalcularEmpleado($permiso->empleado, $permiso->fecha_inicio->toDateString(), $permiso->fecha_fin->toDateString());
    }
}
