<?php

namespace App\Servicios\Facial;

use App\Exceptions\ErrorNegocio;

/**
 * Motor de reconocimiento facial. La implementación actual corre modelos ONNX dentro de PHP
 * (MotorFacialOnnx); la interfaz permite cambiar de motor sin tocar el resto del sistema.
 */
interface ProveedorFacial
{
    /**
     * Detecta un único rostro en la imagen (bytes JPEG/PNG) y calcula su plantilla.
     *
     * @throws ErrorNegocio ROSTRO_NO_DETECTADO, VARIOS_ROSTROS, ROSTRO_PEQUENO, IMAGEN_INVALIDA
     */
    public function analizar(string $imagen): AnalisisRostro;

    /**
     * Sólo ubica el rostro (sin plantilla), con las mismas reglas que analizar(): más rápido, para saber si
     * hay alguien frente a la cámara.
     *
     * @throws ErrorNegocio ROSTRO_NO_DETECTADO, VARIOS_ROSTROS, ROSTRO_PEQUENO, IMAGEN_INVALIDA
     */
    public function detectar(string $imagen): RostroDetectado;

    /** Similitud coseno entre dos plantillas (−1 a 1; mayor = más parecido). */
    public function similitud(array $plantillaA, array $plantillaB): float;
}
