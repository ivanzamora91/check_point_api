<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Jornada;
use App\Models\SolicitudTiempoExtra;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tiempo extra en tres pasos separados: el motor lo calcula, alguien lo solicita (el empleado o su
 * supervisor) y otra persona lo autoriza total o parcialmente. Lo autorizado queda en la jornada.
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
