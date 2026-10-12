<?php

namespace App\Notifications;

use App\Models\Cuenta;
use App\Models\Suscripcion;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Recordatorio de vencimiento para el administrador y el contacto de la cuenta.
 */
class NotificacionVencimiento extends Notification
{
    public function __construct(
        private readonly Cuenta $cuenta,
        private readonly Suscripcion $suscripcion,
        private readonly string $tipo,
        private readonly int $diasRestantes,
    ) {}

    public function via(object $notificable): array
    {
        return ['mail'];
    }

    public function toMail(object $notificable): MailMessage
    {
        $vencimiento = $this->suscripcion->fecha_vencimiento->format('d/m/Y');
        $limite = $this->suscripcion->fechaLimiteGracia()->format('d/m/Y');
        $cuenta = $this->cuenta->nombre;

        $mensaje = (new MailMessage)->greeting('Hola');

        return match ($this->tipo) {
            'suspension' => $mensaje
                ->subject("Check Point: la cuenta {$cuenta} fue suspendida")
                ->error()
                ->line("La suscripción de {$cuenta} venció el {$vencimiento} y terminó el periodo de gracia.")
                ->line('Sus usuarios y empleados ya no pueden registrar asistencia. La información se conserva.')
                ->line('Para reactivar el servicio, contacte a su ejecutivo de cuenta.'),
            'gracia' => $mensaje
                ->subject("Check Point: la suscripción de {$cuenta} venció")
                ->line("La suscripción venció el {$vencimiento}. El servicio seguirá funcionando hasta el {$limite}.")
                ->line('Después de esa fecha la cuenta se suspenderá automáticamente si no se renueva.'),
            default => $mensaje
                ->subject("Check Point: la suscripción de {$cuenta} vence en {$this->diasRestantes} día(s)")
                ->line("La suscripción de {$cuenta} vence el {$vencimiento}.")
                ->line('Renueve a tiempo para que sus empleados no dejen de registrar asistencia.'),
        };
    }
}
