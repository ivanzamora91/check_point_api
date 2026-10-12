<?php

use Illuminate\Http\JsonResponse;

if (! function_exists('respuestaError')) {
    /**
     * Formato único de error de la API: { "codigo": "...", "mensaje": "...", ...datos }.
     */
    function respuestaError(string $codigo, string $mensaje, int $estado, array $datos = []): JsonResponse
    {
        return response()->json(['codigo' => $codigo, 'mensaje' => $mensaje, ...$datos], $estado);
    }
}
