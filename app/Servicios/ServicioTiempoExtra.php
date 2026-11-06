<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Jornada;
use App\Models\SolicitudTiempoExtra;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tiempo extra: el motor lo calcula de las checadas y quien tiene `tiempo_extra.autorizar` lo autoriza
 * directamente sobre el día (total, parcial o rechazado), uno por uno o por lote. El empleado o su supervisor
 * pueden justificarlo antes (una "solicitud" con motivo), pero no es requisito. Lo autorizado queda en la jornada.
 * Cada decisión queda registrada en solicitudes_tiempo_extra; la autorización directa la registra el propio
 * autorizador como solicitante (solicitado_por = revisado_por).
 */
class ServicioTiempoExtra
{
    /** Sólo se solicita el extra de días recientes. */
    public const DIAS_PARA_SOLICITAR = 30;

    public function solicitar(Jornada $jornada, int $minutos, string $motivo, Usuario $usuario): SolicitudTiempoExtra
    {
        if (! $jornada->es_vigente) {
            throw new ErrorNegocio('JORNADA_NO_VIGENTE', 'La jornada se recalculó; actualice la página e intente de nuevo.', 422);
        }

        if ($jornada->minuto_extra_calculado === 0) {
            throw new ErrorNegocio('SIN_TIEMPO_EXTRA', 'Ese día no tiene tiempo extra calculado.', 422);
        }

        if ($minutos > $jornada->minuto_extra_calculado) {
            throw new ErrorNegocio('MINUTOS_EXCEDIDOS', "No puede solicitar más de los {$jornada->minuto_extra_calculado} min calculados.", 422);
        }

        $limite = CarbonImmutable::now($jornada->empresa->zona_horaria)->subDays(self::DIAS_PARA_SOLICITAR)->toDateString();
        if ($jornada->fecha->toDateString() < $limite) {
            throw new ErrorNegocio('FUERA_DE_PLAZO', 'El tiempo extra se solicita dentro de los '.self::DIAS_PARA_SOLICITAR.' días siguientes.', 422);
        }

        return DB::transaction(function () use ($jornada, $minutos, $motivo, $usuario) {
            $existente = SolicitudTiempoExtra::where('empleado_id', $jornada->empleado_id)
                ->whereDate('fecha', $jornada->fecha)
                ->whereIn('estatus', SolicitudTiempoExtra::ACTIVAS)
                ->lockForUpdate()
                ->exists();

            if ($existente) {
                throw new ErrorNegocio('SOLICITUD_EXISTENTE', 'Ya hay una solicitud de tiempo extra para ese día.', 422);
            }

            return SolicitudTiempoExtra::create([
                'empresa_id' => $jornada->empresa_id,
                'empleado_id' => $jornada->empleado_id,
                'fecha' => $jornada->fecha->toDateString(),
                'jornada_id' => $jornada->id,
                'minuto_calculado' => $jornada->minuto_extra_calculado,
                'minuto_solicitado' => $minutos,
                'motivo' => $motivo,
                'estatus' => SolicitudTiempoExtra::PENDIENTE,
                'solicitado_por' => $usuario->id,
            ]);
        });
    }

    /**
     * @param  'aprobar'|'parcial'|'rechazar'  $decision
     */
    public function revisar(SolicitudTiempoExtra $solicitud, string $decision, ?int $minutos, ?string $comentario, Usuario $usuario): SolicitudTiempoExtra
    {
        if ($solicitud->estatus !== SolicitudTiempoExtra::PENDIENTE) {
            throw new ErrorNegocio('SOLICITUD_NO_PENDIENTE', 'La solicitud ya fue revisada.', 422);
        }

        // Quien solicita no autoriza (salvo el administrador de la cuenta), ni nadie su propio extra.
        $propia = $solicitud->empleado->usuario_id === $usuario->id;
        if ($propia || ($solicitud->solicitado_por === $usuario->id && ! $usuario->esAdministradorCuenta())) {
            throw new ErrorNegocio('AUTORIZACION_PROPIA', 'Otra persona debe autorizar esta solicitud.', 403);
        }

        return $this->decidir($solicitud, $decision, $minutos, $comentario, $usuario);
    }

    /** Registra la decisión y la anota en la jornada vigente del día. */
    private function decidir(SolicitudTiempoExtra $solicitud, string $decision, ?int $minutos, ?string $comentario, Usuario $usuario): SolicitudTiempoExtra
    {
        $aprobado = match ($decision) {
            'aprobar' => $solicitud->minuto_solicitado,
            'parcial' => $minutos,
            'rechazar' => 0,
        };

        if ($decision === 'parcial' && ($aprobado < 1 || $aprobado >= $solicitud->minuto_solicitado)) {
            throw new ErrorNegocio('MINUTOS_INVALIDOS', 'Una aprobación parcial debe ser de 1 a '.($solicitud->minuto_solicitado - 1).' min.', 422);
        }

        DB::transaction(function () use ($solicitud, $decision, $aprobado, $comentario, $usuario) {
            $solicitud->update([
                'estatus' => match ($decision) {
                    'aprobar' => SolicitudTiempoExtra::APROBADA,
                    'parcial' => SolicitudTiempoExtra::PARCIAL,
                    'rechazar' => SolicitudTiempoExtra::RECHAZADA,
                },
                'minuto_aprobado' => $aprobado,
                'revisado_por' => $usuario->id,
                'fecha_revision' => CarbonImmutable::now('UTC'),
                'comentario' => $comentario,
            ]);

            // La autorización no es un recálculo: se anota en la versión vigente del día.
            Jornada::where('empleado_id', $solicitud->empleado_id)
                ->whereDate('fecha', $solicitud->fecha)
                ->where('es_vigente', true)
                ->get()
                ->each(fn (Jornada $j) => $j->update(['minuto_extra_autorizado' => min($aprobado, $j->minuto_extra_calculado)]));
        });

        return $solicitud;
    }

    /**
     * Autoriza (o rechaza) el extra calculado de un día sin que nadie lo haya pedido. Si el empleado o su
     * supervisor lo justificaron, se resuelve esa solicitud. Sin plazo: RH puede autorizar semanas pasadas.
     *
     * @param  'aprobar'|'parcial'|'rechazar'  $decision  aprobar = todo lo calculado (o lo solicitado, si hay justificación)
     */
    public function autorizarJornada(Jornada $jornada, string $decision, ?int $minutos, ?string $comentario, Usuario $usuario): SolicitudTiempoExtra
    {
        if (! $jornada->es_vigente) {
            throw new ErrorNegocio('JORNADA_NO_VIGENTE', 'La jornada se recalculó; actualice la página e intente de nuevo.', 422);
        }

        if ($jornada->minuto_extra_calculado === 0) {
            throw new ErrorNegocio('SIN_TIEMPO_EXTRA', 'Ese día no tiene tiempo extra calculado.', 422);
        }

        if ($jornada->empleado->usuario_id === $usuario->id) {
            throw new ErrorNegocio('AUTORIZACION_PROPIA', 'Otra persona debe autorizar su tiempo extra.', 403);
        }

        return DB::transaction(function () use ($jornada, $decision, $minutos, $comentario, $usuario) {
            $existente = SolicitudTiempoExtra::where('empleado_id', $jornada->empleado_id)
                ->whereDate('fecha', $jornada->fecha)
                ->whereIn('estatus', [...SolicitudTiempoExtra::ACTIVAS, SolicitudTiempoExtra::RECHAZADA])
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($existente && $existente->estatus !== SolicitudTiempoExtra::PENDIENTE) {
                throw new ErrorNegocio('EXTRA_YA_REVISADO', 'El extra de ese día ya se autorizó o rechazó.', 422);
            }

            // Justificado por el empleado o su supervisor: se resuelve su solicitud.
            if ($existente) {
                return $this->revisar($existente, $decision, $minutos, $comentario, $usuario);
            }

            $solicitud = SolicitudTiempoExtra::create([
                'empresa_id' => $jornada->empresa_id,
                'empleado_id' => $jornada->empleado_id,
                'fecha' => $jornada->fecha->toDateString(),
                'jornada_id' => $jornada->id,
                'minuto_calculado' => $jornada->minuto_extra_calculado,
                'minuto_solicitado' => $jornada->minuto_extra_calculado,
                'motivo' => SolicitudTiempoExtra::MOTIVO_DIRECTA,
                'estatus' => SolicitudTiempoExtra::PENDIENTE,
                'solicitado_por' => $usuario->id,
            ]);

            return $this->decidir($solicitud, $decision, $minutos, $comentario, $usuario);
        });
    }

    /**
     * Varias jornadas con la misma decisión (aprobar todo lo calculado o rechazar). Cada una por separado:
     * las que no se pueden se reportan sin detener las demás.
     *
     * @param  iterable<Jornada>  $jornadas
     * @param  'aprobar'|'rechazar'  $decision
     * @return array{procesadas: int, errores: list<array{jornada_id: int, mensaje: string}>}
     */
    public function autorizarLote(iterable $jornadas, string $decision, ?string $comentario, Usuario $usuario): array
    {
        $procesadas = 0;
        $errores = [];
        foreach ($jornadas as $jornada) {
            try {
                $this->autorizarJornada($jornada, $decision, null, $comentario, $usuario);
                $procesadas++;
            } catch (ErrorNegocio $e) {
                $errores[] = ['jornada_id' => $jornada->id, 'mensaje' => $e->getMessage()];
            }
        }

        return ['procesadas' => $procesadas, 'errores' => $errores];
    }

    /** El que la pidió la retira mientras siga pendiente. */
    public function cancelar(SolicitudTiempoExtra $solicitud, Usuario $usuario): SolicitudTiempoExtra
    {
        if ($solicitud->estatus !== SolicitudTiempoExtra::PENDIENTE || $solicitud->solicitado_por !== $usuario->id) {
            throw new ErrorNegocio('SOLICITUD_NO_CANCELABLE', 'Sólo quien la solicitó puede retirarla mientras esté pendiente.', 422);
        }

        $solicitud->update(['estatus' => SolicitudTiempoExtra::CANCELADA]);

        return $solicitud;
    }
}
