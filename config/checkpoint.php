<?php

return [

    // Administrador de la plataforma creado por DatabaseSeeder.
    'admin_sistema' => [
        'correo' => env('ADMIN_SISTEMA_CORREO'),
        'contrasena' => env('ADMIN_SISTEMA_CONTRASENA'),
    ],

    // Contraseña de los usuarios de DemoSeeder (sólo desarrollo).
    'demo_contrasena' => env('DEMO_CONTRASENA'),

    // Dirección del portal web (enlaces de los correos).
    'portal_url' => rtrim(env('KRON_PORTAL_URL', 'http://localhost:3000'), '/'),

    // Zona horaria con la que se decide si una suscripción ya venció y cuándo corre la revisión diaria.
    'zona_horaria' => env('CHECKPOINT_ZONA_HORARIA', 'America/Mexico_City'),

    'suscripciones' => [
        // Días que la cuenta sigue operando después del vencimiento.
        'dias_gracia' => (int) env('SUSCRIPCION_DIAS_GRACIA', 15),

        // Recordatorios antes del vencimiento (días restantes).
        'avisos_dias' => [30, 15, 7, 1],
    ],

];
