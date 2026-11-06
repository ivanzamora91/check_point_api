<?php

use Illuminate\Support\Facades\Schedule;

// Requiere en el servidor: * * * * * php artisan schedule:run
Schedule::command('cuentas:revisar-vencimientos')
    ->dailyAt('00:10')
    ->timezone(config('checkpoint.zona_horaria'))
    ->withoutOverlapping()
    ->onOneServer();

// Tokens de sesión vencidos (ver SANCTUM_EXPIRACION_MINUTOS).
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();

// Las contraseñas de los lotes de credenciales sólo se conservan 48 horas.
Schedule::command('credenciales:purgar')->hourly()->onOneServer();

// Cierra el día anterior: faltas y checadas faltantes de quien no checó nada.
Schedule::command('asistencia:calcular')
    ->dailyAt('01:30')
    ->timezone(config('checkpoint.zona_horaria'))
    ->withoutOverlapping()
    ->onOneServer();

// Vacaciones: el periodo de cada aniversario cumplido (empresas con el módulo activo).
Schedule::command('vacaciones:aniversarios')
    ->dailyAt('00:30')
    ->timezone(config('checkpoint.zona_horaria'))
    ->withoutOverlapping()
    ->onOneServer();
