<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\AsignacionLaboral;
use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\MovimientoEstatus;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida del empleado: alta, baja, reingreso y cambios de asignación.
 * Cada movimiento queda en movimientos_estatus y cada cambio de área/puesto en asignaciones_laborales.
 */
class ServicioEmpleados
{
    public function __construct(
        private readonly ServicioSuscripcion $suscripciones,
    ) {}

    /**
     * @param  array  $datos  datos personales + numero_empleado + fecha_alta
     * @param  array  $asignacion  division_id, departamento_id, puesto_id, jefe_empleado_id (opcionales)
     */
    public function alta(Empresa $empresa, array $datos, array $asignacion, Usuario $registrador): Empleado
    {
        return DB::transaction(function () use ($empresa, $datos, $asignacion, $registrador) {
            $this->suscripciones->validarLimiteEmpleados($this->bloquearCuenta($empresa));

            return $this->crear($empresa, $datos, $asignacion, $registrador);
        });
    }

    /**
     * Inserta sin validar límite ni bloquear (lo hace quien llama, p. ej. la importación por lote).
     */
    public function crear(Empresa $empresa, array $datos, array $asignacion, Usuario $registrador): Empleado
    {
        $empleado = $empresa->empleados()->create([...$datos, 'estatus' => Empleado::ALTA]);

        $this->crearAsignacion($empleado, $asignacion, $empleado->fecha_alta->toDateString(), 'Alta', $registrador);
        $this->registrarMovimiento($empleado, MovimientoEstatus::ALTA, $empleado->fecha_alta->toDateString(), null, $registrador);

        return $empleado;
    }

    /**
     * Baja: cierra la asignación vigente, desactiva su usuario y cierra sus sesiones.
     */
    public function baja(Empleado $empleado, string $fecha, string $motivo, Usuario $registrador): Empleado
    {
        if (! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('EMPLEADO_YA_DE_BAJA', 'El empleado ya está dado de baja.', 422);
        }

        if ($fecha < $empleado->fecha_alta->toDateString()) {
            throw new ErrorNegocio('FECHA_INVALIDA', 'La fecha de baja no puede ser anterior a la fecha de alta.', 422);
        }

        return DB::transaction(function () use ($empleado, $fecha, $motivo, $registrador) {
            $empleado->update(['estatus' => Empleado::BAJA, 'fecha_baja' => $fecha, 'motivo_baja' => $motivo]);

            $empleado->asignacionVigente?->update(['fecha_fin' => $fecha]);

            if ($empleado->usuario) {
                $empleado->usuario->forceFill(['activo' => false])->save();
                $empleado->usuario->tokens()->delete();
            }

            $this->registrarMovimiento($empleado, MovimientoEstatus::BAJA, $fecha, $motivo, $registrador);

            return $empleado->refresh();
        });
    }

    /**
     * Reingreso con el mismo número de empleado e historial. Cuenta de nuevo contra el límite del plan.
     */
    public function reingreso(Empleado $empleado, string $fecha, ?string $motivo, array $asignacion, Usuario $registrador): Empleado
    {
        if ($empleado->estaEnAlta()) {
            throw new ErrorNegocio('EMPLEADO_EN_ALTA', 'El empleado ya está en alta.', 422);
        }

        if ($fecha <= $empleado->fecha_baja->toDateString()) {
            throw new ErrorNegocio('FECHA_INVALIDA', 'La fecha de reingreso debe ser posterior a la fecha de baja ('.$empleado->fecha_baja->format('d/m/Y').').', 422);
        }

        return DB::transaction(function () use ($empleado, $fecha, $motivo, $asignacion, $registrador) {
            $this->suscripciones->validarLimiteEmpleados($this->bloquearCuenta($empleado->empresa));

            $empleado->update([
                'estatus' => Empleado::ALTA,
                'fecha_alta' => $fecha,
                'fecha_baja' => null,
                'motivo_baja' => null,
            ]);

            // Sin datos nuevos, regresa al área y puesto que tenía al darse de baja.
            if ($asignacion === []) {
                $anterior = $empleado->asignaciones()->latest('fecha_inicio')->latest('id')->first();
                $asignacion = $anterior?->only(['division_id', 'departamento_id', 'puesto_id', 'jefe_empleado_id']) ?? [];
            }

            $this->crearAsignacion($empleado, $asignacion, $fecha, 'Reingreso', $registrador);

            $empleado->usuario?->forceFill(['activo' => true])->save();

            $this->registrarMovimiento($empleado, MovimientoEstatus::REINGRESO, $fecha, $motivo, $registrador);

            return $empleado->refresh();
        });
    }

    /**
     * Nueva asignación a partir de una fecha; la anterior termina el día previo.
     */
    public function cambiarAsignacion(Empleado $empleado, array $asignacion, string $fechaInicio, ?string $motivo, Usuario $registrador): AsignacionLaboral
    {
        if (! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('EMPLEADO_DE_BAJA', 'No se puede cambiar la asignación de un empleado dado de baja.', 422);
        }

        $vigente = $empleado->asignacionVigente;

        if ($vigente && $fechaInicio <= $vigente->fecha_inicio->toDateString()) {
            throw new ErrorNegocio(
                'FECHA_INVALIDA',
                'El cambio debe iniciar después del '.$vigente->fecha_inicio->format('d/m/Y').', inicio de la asignación actual.',
                422,
            );
        }

        return DB::transaction(function () use ($empleado, $vigente, $asignacion, $fechaInicio, $motivo, $registrador) {
            $vigente?->update(['fecha_fin' => CarbonImmutable::parse($fechaInicio)->subDay()->toDateString()]);

            return $this->crearAsignacion($empleado, $asignacion, $fechaInicio, $motivo, $registrador);
        });
    }

    private function crearAsignacion(Empleado $empleado, array $asignacion, string $fechaInicio, ?string $motivo, Usuario $registrador): AsignacionLaboral
    {
        // La división se toma del departamento cuando éste pertenece a una.
        if (! empty($asignacion['departamento_id'])) {
            $divisionDelDepartamento = Departamento::whereKey($asignacion['departamento_id'])->value('division_id');
            $asignacion['division_id'] = $divisionDelDepartamento ?? ($asignacion['division_id'] ?? null);
        }

        return $empleado->asignaciones()->create([
            'empresa_id' => $empleado->empresa_id,
            'division_id' => $asignacion['division_id'] ?? null,
            'departamento_id' => $asignacion['departamento_id'] ?? null,
            'puesto_id' => $asignacion['puesto_id'] ?? null,
            'jefe_empleado_id' => $asignacion['jefe_empleado_id'] ?? null,
            'fecha_inicio' => $fechaInicio,
            'motivo' => $motivo,
            'registrado_por' => $registrador->id,
        ]);
    }

    private function registrarMovimiento(Empleado $empleado, string $tipo, string $fecha, ?string $motivo, Usuario $registrador): void
    {
        $empleado->movimientos()->create([
            'tipo' => $tipo,
            'fecha' => $fecha,
            'motivo' => $motivo,
            'usuario_id' => $registrador->id,
        ]);
    }

    /** Bloquea la fila de la cuenta para serializar altas concurrentes contra el límite del plan. */
    public function bloquearCuenta(Empresa $empresa): Cuenta
    {
        return Cuenta::lockForUpdate()->findOrFail($empresa->cuenta_id);
    }
}
