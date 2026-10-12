<?php

namespace App\Servicios\Facial;

use FFI;
use OnnxRuntime\OrtValue;

/**
 * Escribe en un tensor float32 de un solo golpe (pack + memcpy).
 * Asignar elemento por elemento vía FFI es mucho más lento con cientos de miles de valores.
 */
final class TensorBinario
{
    /**
     * @param  list<int|float>  $valores  en el orden de memoria del tensor
     */
    public static function copiar(OrtValue $tensor, array $valores): void
    {
        self::escribir($tensor, pack('g*', ...$valores));
    }

    /** @param  string  $binario  float32 little-endian, exactamente del tamaño del tensor */
    public static function escribir(OrtValue $tensor, string $binario): void
    {
        FFI::memcpy($tensor->dataPtr(), $binario, strlen($binario));
    }
}
