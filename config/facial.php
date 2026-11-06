<?php

return [

    /*
    | Modelos ONNX (OpenCV Zoo, licencias MIT / Apache 2.0). Se descargan con:
    |   php -d extension=ffi artisan facial:descargar-modelos
    */
    'modelos' => [
        'detector' => [
            'archivo' => storage_path('app/modelos/face_detection_yunet_2023mar.onnx'),
            'url' => 'https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx',
            'sha256' => '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4',
        ],
        'reconocimiento' => [
            'archivo' => storage_path('app/modelos/face_recognition_sface_2021dec.onnx'),
            'url' => 'https://github.com/opencv/opencv_zoo/raw/main/models/face_recognition_sface/face_recognition_sface_2021dec.onnx',
            'sha256' => '0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79',
        ],
    ],

    // Confianza mínima (0–1) para aceptar una detección de rostro.
    'confianza_deteccion' => (float) env('FACIAL_CONFIANZA_DETECCION', 0.9),

    // Similitud coseno mínima para considerar que dos rostros son la misma persona.
    // 0.363 es el valor de referencia de SFace; se calibra con fotos reales (facial:evaluar).
    'umbral_coincidencia' => (float) env('FACIAL_UMBRAL_COINCIDENCIA', 0.363),

    // Rostro mínimo en píxeles (lado menor de la caja) para que la plantilla sea confiable.
    'tamano_minimo_rostro' => (int) env('FACIAL_TAMANO_MINIMO_ROSTRO', 80),

    // Identificación 1:N (kiosco): además del umbral, el mejor candidato debe superar al segundo por este margen.
    'margen_identificacion' => (float) env('FACIAL_MARGEN_IDENTIFICACION', 0.05),

    // Prueba de vida por reto: entre las capturas, el giro de la cabeza (posición de la nariz respecto a los
    // ojos, en anchos entre ojos) debe variar al menos esto. Una foto impresa no cambia esa proporción al moverla.
    'giro_minimo_prueba_vida' => (float) env('FACIAL_GIRO_MINIMO', 0.18),

    // Kiosco automático: quien sigue frente a la cámara tras checar no registra otra checada en este lapso.
    'minutos_entre_checadas_kiosco' => (int) env('FACIAL_MINUTOS_ENTRE_CHECADAS_KIOSCO', 2),

    // Capturas para registrar el rostro de un empleado.
    'capturas_minimas' => 3,
    'capturas_maximas' => 5,

    // Llave dedicada (base64, 32 bytes) para cifrar las plantillas; sin ella se usa APP_KEY.
    // Generar: php -r "echo 'base64:'.base64_encode(random_bytes(32));"
    'llave' => env('FACIAL_LLAVE'),

    // Versión de los modelos con que se calcularon las plantillas (al cambiar de modelo hay que volver a registrar).
    'version_modelo' => 'yunet-2023mar+sface-2021dec',

    // Versión del aviso de privacidad que acepta el empleado al registrar su rostro.
    'version_aviso' => '2026-10',

];
