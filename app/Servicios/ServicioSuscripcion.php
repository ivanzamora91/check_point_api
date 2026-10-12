<?php

namespace App\Servicios;

use App\Enums\EstatusCuenta;
use App\Enums\TipoUsuario;
use App\Exceptions\ErrorNegocio;
use App\Models\AvisoSuscripcion;
use App\Models\Cuenta;
use App\Models\Empleado;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Vigencia de las cuentas contratantes. El cobro vive fuera del sistema: aquí sólo se registran
 * renovaciones y se decide si la cuenta opera (activa / en gracia) o no (suspendida / cancelada).
 */
class ServicioSuscripcion
{
    public function __construct(
        private readonly ServicioAuditoria $auditoria,
        private readonly GeneradorContrasena $generador,
    ) {}

    /** Hoy en la zona horaria de la plataforma (las fechas de suscripción son días, no instantes). */
    public function hoy(): CarbonImmutable
    {
        return CarbonImmutable::now(config('checkpoint.zona_horaria'))->startOfDay();
    }

    /**
     * Alta de una cuenta con su administrador y su primera suscripción.
     *
     * @return array{cuenta: Cuenta, administrador: Usuario, contrasena: string}
     */
    public function crearCuenta(array $datosCuenta, array $datosAdministrador, array $datosSuscripcion, Usuario $registrador): array
    {
        return DB::transaction(function () use ($datosCuenta, $datosAdministrador, $datosSuscripcion, $registrador) {
            $cuenta = Cuenta::create([...$datosCuenta, 'estatus' => EstatusCuenta::Activa]);

            $this->registrarSuscripcion($cuenta, $datosSuscripcion, $registrador);

            $contrasena = $this->generador->temporal();
            $administrador = Usuario::create([
                'cuenta_id' => $cuenta->id,
                'nombre' => $datosAdministrador['nombre'],
                'correo' => Str::lower($datosAdministrador['correo']),
                'contrasena' => $contrasena,
                'tipo' => TipoUsuario::Cuenta,
                'debe_cambiar_contrasena' => true,
            ]);

            $this->sincronizarEstatus($cuenta);

            return ['cuenta' => $cuenta->refresh(), 'administrador' => $administrador, 'contrasena' => $contrasena];
        });
    }

    /**
     * Renueva la suscripción. Por omisión continúa sin huecos desde el vencimiento anterior
     * (si se renueva dentro de la gracia) o inicia hoy (si ya estaba suspendida), por un año.
     */
    public function renovar(Cuenta $cuenta, array $datos, Usuario $registrador): Suscripcion
    {
        return DB::transaction(function () use ($cuenta, $datos, $registrador) {
            $suscripcion = $this->registrarSuscripcion($cuenta, $datos, $registrador);

            $this->auditoria->registrar('renovar_suscripcion', $cuenta, valorNuevo: [
                'plan_id' => $suscripcion->plan_id,
                'fecha_inicio' => $suscripcion->fecha_inicio->toDateString(),
                'fecha_vencimiento' => $suscripcion->fecha_vencimiento->toDateString(),
            ], motivo: $datos['nota'] ?? null);

            $this->sincronizarEstatus($cuenta);

            return $suscripcion;
        });
    }

    public function suspender(Cuenta $cuenta, string $motivo): void
    {
        $cuenta->update([
            'estatus' => EstatusCuenta::Suspendida,
            'es_suspension_manual' => true,
            'fecha_suspension' => now(),
            'motivo_suspension' => $motivo,
        ]);

        $this->revocarAccesos($cuenta);
        $this->auditoria->registrar('suspender_cuenta', $cuenta, motivo: $motivo);
    }

    public function cancelar(Cuenta $cuenta, string $motivo): void
    {
        $cuenta->update([
            'estatus' => EstatusCuenta::Cancelada,
            'fecha_suspension' => now(),
            'motivo_suspension' => $motivo,
        ]);

        $this->revocarAccesos($cuenta);
        $this->auditoria->registrar('cancelar_cuenta', $cuenta, motivo: $motivo);
    }

    /**
     * Quita una suspensión manual o cancelación. El estatus resultante depende de la vigencia:
     * si la suscripción ya venció, la cuenta sigue suspendida hasta que se renueve.
     */
    public function reactivar(Cuenta $cuenta, ?string $motivo): EstatusCuenta
    {
        $cuenta->update([
            'es_suspension_manual' => false,
            'estatus' => $cuenta->estatus === EstatusCuenta::Cancelada ? EstatusCuenta::Suspendida : $cuenta->estatus,
        ]);

        $this->auditoria->registrar('reactivar_cuenta', $cuenta, motivo: $motivo);

        return $this->sincronizarEstatus($cuenta);
    }

    public function estatusCalculado(Cuenta $cuenta): EstatusCuenta
    {
        if ($cuenta->estatus === EstatusCuenta::Cancelada) {
            return EstatusCuenta::Cancelada;
        }

        if ($cuenta->es_suspension_manual) {
            return EstatusCuenta::Suspendida;
        }

        $ultima = $cuenta->ultimaSuscripcion()->first();
        $hoy = $this->hoy()->toDateString();

        return match (true) {
            $ultima === null => EstatusCuenta::Suspendida,
            $hoy <= $ultima->fecha_vencimiento->toDateString() => EstatusCuenta::Activa,
            $hoy <= $ultima->fechaLimiteGracia()->toDateString() => EstatusCuenta::EnGracia,
            default => EstatusCuenta::Suspendida,
        };
    }

    /**
     * Ajusta el estatus guardado al calculado. Al dejar de operar se revocan las sesiones.
     */
    public function sincronizarEstatus(Cuenta $cuenta): EstatusCuenta
    {
        $nuevo = $this->estatusCalculado($cuenta);

        if ($nuevo === $cuenta->estatus) {
            return $nuevo;
        }

        $cuenta->update($nuevo->permiteOperar()
            ? ['estatus' => $nuevo, 'fecha_suspension' => null, 'motivo_suspension' => null]
            : ['estatus' => $nuevo, 'fecha_suspension' => now(), 'motivo_suspension' => 'Suscripción vencida sin renovación']);

        if (! $nuevo->permiteOperar()) {
            $this->revocarAccesos($cuenta);
        }

        return $nuevo;
    }

    /** Plan que rige hoy: el de la suscripción en curso o, si no hay, el de la última. */
    public function planVigente(Cuenta $cuenta): ?Plan
    {
        $enCurso = $cuenta->suscripciones()
            ->where('estatus', Suscripcion::ACTIVA)
            ->whereDate('fecha_inicio', '<=', $this->hoy()->toDateString())
            ->latest('fecha_inicio')
            ->first();

        return ($enCurso ?? $cuenta->ultimaSuscripcion()->first())?->plan;
    }

    /**
     * @return array{empresas: int, empleados: int}
     */
    public function uso(Cuenta $cuenta): array
    {
        return [
            'empresas' => $cuenta->empresas()->count(),
            'empleados' => $this->empleadosEnAlta($cuenta),
        ];
    }

    /** Empleados en alta de todas las empresas de la cuenta (lo que cuenta contra el plan). */
    public function empleadosEnAlta(Cuenta $cuenta): int
    {
        return Empleado::enAlta()->whereIn('empresa_id', $cuenta->empresas()->select('id'))->count();
    }

    /**
     * Debe llamarse dentro de una transacción con la cuenta bloqueada (lockForUpdate),
     * para que altas simultáneas no rebasen el límite.
     */
    public function validarLimiteEmpleados(Cuenta $cuenta, int $nuevos = 1): void
    {
        $plan = $this->planVigente($cuenta);

        if ($plan === null) {
            throw new ErrorNegocio('SIN_PLAN', 'La cuenta no tiene un plan vigente.', 422);
        }

        $disponibles = $plan->limite_empleado - $this->empleadosEnAlta($cuenta);

        if ($nuevos > $disponibles) {
            throw new ErrorNegocio(
                'LIMITE_EMPLEADOS',
                "Su plan permite {$plan->limite_empleado} empleados en alta y quedan ".max(0, $disponibles).' lugares. Dé de baja empleados o amplíe su plan.',
                422,
                ['disponibles' => max(0, $disponibles)],
            );
        }
    }

    public function validarLimiteEmpresas(Cuenta $cuenta): void
    {
        $plan = $this->planVigente($cuenta);

        if ($plan === null) {
            throw new ErrorNegocio('SIN_PLAN', 'La cuenta no tiene un plan vigente.', 422);
        }

        if ($cuenta->empresas()->count() >= $plan->limite_empresa) {
            throw new ErrorNegocio(
                'LIMITE_EMPRESAS',
                "Su plan permite hasta {$plan->limite_empresa} empresa(s). Contacte a su ejecutivo para ampliarlo.",
                422,
            );
        }
    }

    /**
     * Recordatorio que corresponde hoy y aún no se envía: dias_30, dias_15, dias_7, dias_1, gracia o suspension.
     * Si un día no corrió la revisión, el siguiente envía el aviso más urgente que aplique.
     */
    public function avisoPendiente(Cuenta $cuenta): ?array
    {
        $ultima = $cuenta->ultimaSuscripcion()->first();

        if ($ultima === null || $cuenta->estatus === EstatusCuenta::Cancelada || $cuenta->es_suspension_manual) {
            return null;
        }

        $vencimiento = CarbonImmutable::parse($ultima->fecha_vencimiento->toDateString(), config('checkpoint.zona_horaria'));
        $diasRestantes = (int) $this->hoy()->diffInDays($vencimiento, false);

        // El umbral más cercano que ya se alcanzó (p. ej. con 12 días restantes → 15).
        $umbral = collect(config('checkpoint.suscripciones.avisos_dias'))
            ->sort()
            ->first(fn (int $dias) => $diasRestantes <= $dias);

        $tipo = match ($cuenta->estatus) {
            EstatusCuenta::Suspendida => 'suspension',
            EstatusCuenta::EnGracia => 'gracia',
            default => $umbral === null ? null : "dias_{$umbral}",
        };

        if ($tipo === null || $ultima->avisos()->where('tipo', $tipo)->exists()) {
            return null;
        }

        return ['tipo' => $tipo, 'suscripcion' => $ultima, 'dias_restantes' => $diasRestantes];
    }

    public function marcarAvisoEnviado(Suscripcion $suscripcion, string $tipo): void
    {
        AvisoSuscripcion::create(['suscripcion_id' => $suscripcion->id, 'tipo' => $tipo, 'fecha_envio' => now()]);
    }

    private function registrarSuscripcion(Cuenta $cuenta, array $datos, Usuario $registrador): Suscripcion
    {
        $ultima = $cuenta->ultimaSuscripcion()->first();
        $hoy = $this->hoy();

        $inicio = isset($datos['fecha_inicio'])
            ? CarbonImmutable::parse($datos['fecha_inicio'])
            : ($ultima && $hoy->toDateString() <= $ultima->fechaLimiteGracia()->toDateString()
                ? CarbonImmutable::parse($ultima->fecha_vencimiento->toDateString())->addDay()
                : $hoy);

        $vencimiento = isset($datos['fecha_vencimiento'])
            ? CarbonImmutable::parse($datos['fecha_vencimiento'])
            : $inicio->addYear()->subDay();

        if ($vencimiento->toDateString() < $inicio->toDateString()) {
            throw new ErrorNegocio('FECHAS_INVALIDAS', 'La fecha de vencimiento debe ser posterior a la de inicio.', 422);
        }

        if ($ultima && $inicio->toDateString() <= $ultima->fecha_vencimiento->toDateString()) {
            throw new ErrorNegocio(
                'SUSCRIPCION_TRASLAPADA',
                'La nueva suscripción debe iniciar después del '.$ultima->fecha_vencimiento->format('d/m/Y').', fecha en que vence la actual.',
                422,
            );
        }

        return $cuenta->suscripciones()->create([
            'plan_id' => $datos['plan_id'],
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_vencimiento' => $vencimiento->toDateString(),
            'dias_gracia' => $datos['dias_gracia'] ?? config('checkpoint.suscripciones.dias_gracia'),
            'estatus' => Suscripcion::ACTIVA,
            'registrado_por' => $registrador->id,
            'nota' => $datos['nota'] ?? null,
        ]);
    }

    /** Cierra las sesiones de la cuenta; el administrador de cuenta conserva acceso para ver su estado. */
    private function revocarAccesos(Cuenta $cuenta): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', (new Usuario)->getMorphClass())
            ->whereIn('tokenable_id', Usuario::query()
                ->where('cuenta_id', $cuenta->id)
                ->where('tipo', '!=', TipoUsuario::Cuenta)
                ->select('id'))
            ->delete();
    }
}
