<?php

namespace App\Servicios\Facial;

final readonly class AnalisisRostro
{
    /**
     * @param  list<float>  $plantilla  embedding normalizado (norma L2 = 1)
     */
    public function __construct(
        public array $plantilla,
        public RostroDetectado $rostro,
        public float $milisegundos,
    ) {}
}
