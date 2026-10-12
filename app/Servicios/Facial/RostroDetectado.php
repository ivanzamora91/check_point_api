<?php

namespace App\Servicios\Facial;

final readonly class RostroDetectado
{
    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $caja  x, y, ancho, alto
     * @param  list<array{0: float, 1: float}>  $puntos  ojo derecho, ojo izquierdo, nariz, comisura derecha, comisura izquierda
     */
    public function __construct(
        public array $caja,
        public array $puntos,
        public float $confianza,
    ) {}

    public function ladoMenor(): float
    {
        return min($this->caja[2], $this->caja[3]);
    }
}
