<?php

namespace App\Notifications;

use App\Models\PermisoLaboral;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avisos por correo del módulo de vacaciones (plan, sección 14). Se envían en la cola y sólo después de
 * guardar (afterCommit), para no avisar de algo que al final no quedó.
 *
 * - por_aprobar: al jefe directo o a Recursos Humanos, cuando la solicitud llega a su paso.
 * - avance: al empleado, cuando un paso aprobó y sigue el siguiente.
 * - autorizada / rechazada / cancelada: al empleado.
 */
class NotificacionVacaciones extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPOS = ['por_aprobar', 'avance', 'autorizada', 'rechazada', 'cancelada'];

    public function __construct(
        public readonly PermisoLaboral $permiso,
        public readonly string $tipo,
        public readonly ?string $comentario = null,
        public readonly ?string $quien = null,
    ) {
        $this->afterCommit();
    }

    public function via(object $notificable): array
    {
        // Sin correo (usuario y expediente) no se intenta enviar.
        return $notificable->routeNotificationFor('mail', $this) ? ['mail'] : [];
    }

    public function toMail(object $notificable): MailMessage
    {
        $p = $this->permiso->loadMissing('empleado');
        $empleado = $p->empleado->nombreCompleto();
        $fechas = $p->fecha_inicio->format('d/m/Y').($p->fecha_fin->equalTo($p->fecha_inicio) ? '' : ' al '.$p->fecha_fin->format('d/m/Y'));
        $dias = rtrim(rtrim(number_format((float) $p->dia, 1, '.', ''), '0'), '.');
        $detalle = "{$fechas} ({$dias} ".((float) $p->dia === 1.0 ? 'día hábil' : 'días hábiles').')';
        $portal = config('checkpoint.portal_url');
        // El jefe directo aprueba en "Mis vacaciones" (su equipo); Recursos Humanos, en el panel de la empresa.
        $esJefe = $p->aprobaciones()->where('paso', $p->paso_actual)->value('tipo') === 'jefe_directo';
        $mensaje = (new MailMessage)->greeting('Hola');

        return match ($this->tipo) {
            'por_aprobar' => $mensaje
                ->subject("Kron: {$empleado} pide vacaciones")
                ->line("{$empleado} pide vacaciones del {$detalle}.")
                ->when($p->motivo, fn ($m) => $m->line("Motivo: {$p->motivo}"))
                ->line('Le toca aprobarlas o rechazarlas.')
                ->action('Revisar solicitud', $esJefe ? "{$portal}/mis-vacaciones" : "{$portal}/empresas/{$p->empresa_id}/asistencia/vacaciones"),
            'avance' => $mensaje
                ->subject('Kron: su solicitud de vacaciones avanzó')
                ->line("{$this->quien} aprobó sus vacaciones del {$detalle}.")
                ->line('Ahora las revisa Recursos Humanos; le avisaremos cuando estén autorizadas.')
                ->action('Ver mis vacaciones', "{$portal}/mis-vacaciones"),
            'autorizada' => $mensaje
                ->subject('Kron: sus vacaciones están autorizadas')
                ->line("Sus vacaciones del {$detalle} quedaron autorizadas.")
                ->when($this->comentario, fn ($m) => $m->line("Comentario: {$this->comentario}"))
                ->action('Ver mis vacaciones', "{$portal}/mis-vacaciones"),
            'rechazada' => $mensaje
                ->subject('Kron: su solicitud de vacaciones fue rechazada')
                ->error()
                ->line("{$this->quien} rechazó sus vacaciones del {$detalle}.")
                ->when($this->comentario, fn ($m) => $m->line("Motivo: {$this->comentario}"))
                ->line('Los días regresan a su saldo.')
                ->action('Ver mis vacaciones', "{$portal}/mis-vacaciones"),
            'cancelada' => $mensaje
                ->subject('Kron: sus vacaciones fueron canceladas')
                ->error()
                ->line("Recursos Humanos canceló sus vacaciones del {$detalle}.")
                ->when($this->comentario, fn ($m) => $m->line("Motivo: {$this->comentario}"))
                ->line('Los días regresan a su saldo.')
                ->action('Ver mis vacaciones', "{$portal}/mis-vacaciones"),
        };
    }
}
