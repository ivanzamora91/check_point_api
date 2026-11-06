<?php

namespace Tests\Support;

use App\Exceptions\ErrorNegocio;
use App\Servicios\Facial\AnalisisRostro;
use App\Servicios\Facial\ProveedorFacial;
use App\Servicios\Facial\RostroDetectado;

/**
 * Motor facial de prueba (sin FFI ni modelos). La imagen codifica el resultado en sus dimensiones:
 * - ancho = persona (cada ancho es una persona distinta; 10 = sin rostro),
 * - alto = giro de la cabeza: (alto − 500) / 100 (500 = de frente).
 * Las plantillas son vectores unitarios ortogonales: misma persona = 1, distinta = 0.
 */
final class ProveedorFacialFalso implements ProveedorFacial
{
    public function analizar(string $imagen): AnalisisRostro
    {
        $tamano = @getimagesizefromstring($imagen);

        if ($tamano === false) {
            throw new ErrorNegocio('IMAGEN_INVALIDA', 'La imagen no es válida.', 422);
        }

        [$ancho, $alto] = $tamano;

        if ($ancho === 10) {
            throw new ErrorNegocio('ROSTRO_NO_DETECTADO', 'No se detectó ningún rostro. Mire de frente a la cámara con buena luz.', 422);
        }

        $plantilla = array_fill(0, 128, 0.0);
        $plantilla[$ancho % 128] = 1.0;
        $giro = ($alto - 500) / 100;

        return new AnalisisRostro(
            $plantilla,
            new RostroDetectado([0, 0, 200, 200], [[40.0, 50.0], [60.0, 50.0], [50.0 + $giro * 20, 60.0], [42.0, 70.0], [58.0, 70.0]], 0.95),
            1.0,
        );
    }

    public function detectar(string $imagen): RostroDetectado
    {
        return $this->analizar($imagen)->rostro;
    }

    public function similitud(array $plantillaA, array $plantillaB): float
    {
        return array_sum(array_map(fn ($a, $b) => $a * $b, $plantillaA, $plantillaB));
    }
}
