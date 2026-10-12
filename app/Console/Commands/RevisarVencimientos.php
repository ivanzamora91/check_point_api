<?php

namespace App\Console\Commands;

use App\Enums\EstatusCuenta;
use App\Models\Cuenta;
use App\Notifications\NotificacionVencimiento;
use App\Servicios\ServicioSuscripcion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class RevisarVencimientos extends Command
{
    protected $signature = 'cuentas:revisar-vencimientos';

    protected $description = 'Actualiza el estatus de las cuentas según su vigencia y envía los recordatorios de vencimiento';

    public function handle(ServicioSuscripcion $suscripciones): int
    {
        $cambios = $avisos = 0;

        Cuenta::query()
            ->where('estatus', '!=', EstatusCuenta::Cancelada)
            ->with('administradores')
            ->chunkById(100, function ($cuentas) use ($suscripciones, &$cambios, &$avisos) {
                foreach ($cuentas as $cuenta) {
                    $anterior = $cuenta->estatus;

                    if ($suscripciones->sincronizarEstatus($cuenta) !== $anterior) {
                        $cambios++;
                        $this->line("{$cuenta->nombre}: {$anterior->value} → {$cuenta->estatus->value}");
                    }

                    $aviso = $suscripciones->avisoPendiente($cuenta);

                    if ($aviso === null) {
                        continue;
                    }

                    $notificacion = new NotificacionVencimiento($cuenta, $aviso['suscripcion'], $aviso['tipo'], $aviso['dias_restantes']);
                    $destinatarios = $cuenta->administradores->filter(fn ($usuario) => $usuario->correo && $usuario->activo);

                    Notification::send($destinatarios, $notificacion);

                    if ($cuenta->correo_contacto && ! $destinatarios->contains('correo', $cuenta->correo_contacto)) {
                        Notification::route('mail', $cuenta->correo_contacto)->notify($notificacion);
                    }

                    $suscripciones->marcarAvisoEnviado($aviso['suscripcion'], $aviso['tipo']);
                    $avisos++;
                }
            });

        $this->info("Cuentas con cambio de estatus: {$cambios}. Avisos enviados: {$avisos}.");

        return self::SUCCESS;
    }
}
