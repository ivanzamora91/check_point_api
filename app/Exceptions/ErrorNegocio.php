<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error esperado de una regla de negocio. Los clientes (web/móvil) reaccionan al `codigo`.
 */
class ErrorNegocio extends RuntimeException
{
    public function __construct(
        public readonly string $codigo,
        string $mensaje,
        public readonly int $estado = 422,
        public readonly array $datos = [],
    ) {
        parent::__construct($mensaje);
    }

    public function render(): JsonResponse
    {
        return respuestaError($this->codigo, $this->getMessage(), $this->estado, $this->datos);
    }
}
