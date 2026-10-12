<?php

use App\Exceptions\ErrorNegocio;
use App\Servicios\Facial\ProveedorFacial;

/*
 * Requiere FFI, ONNX Runtime y los modelos (php -d extension=ffi artisan facial:descargar-modelos).
 * Sin ellos las pruebas se omiten.
 */
beforeEach(function () {
    $modelos = array_column(config('facial.modelos'), 'archivo');

    if (! extension_loaded('ffi') || in_array(false, array_map('is_file', $modelos), true)) {
        $this->markTestSkipped('Reconocimiento facial no disponible (FFI o modelos faltantes).');
    }
});

it('rechaza una imagen sin rostro', function () {
    $lienzo = imagecreatetruecolor(400, 400);
    imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 200, 200, 200));
    ob_start();
    imagejpeg($lienzo);
    $sinRostro = ob_get_clean();

    app(ProveedorFacial::class)->analizar($sinRostro);
})->throws(ErrorNegocio::class, 'No se detectó ningún rostro');

it('rechaza datos que no son una imagen', function () {
    app(ProveedorFacial::class)->analizar('esto no es una imagen');
})->throws(ErrorNegocio::class, 'La imagen no es válida');
