<?php

namespace App\Servicios\Facial;

use OnnxRuntime\ElementType;
use OnnxRuntime\InferenceSession;
use OnnxRuntime\OrtValue;

/**
 * Reconocimiento SFace (OpenCV Zoo, Apache 2.0): rostro alineado 112×112 → vector de 128 valores.
 */
final class ExtractorPlantilla
{
    private readonly string $nombreEntrada;

    public function __construct(private readonly InferenceSession $sesion)
    {
        $this->nombreEntrada = $sesion->inputs()[0]['name'];
    }

    /**
     * @param  list<float>  $rostroAlineado  salida de AlineadorRostro::alinear()
     * @return list<float> vector con norma L2 = 1
     */
    public function extraer(array $rostroAlineado): array
    {
        $lado = AlineadorRostro::LADO;
        $tensor = OrtValue::fromShapeAndType([1, 3, $lado, $lado], ElementType::Float);
        TensorBinario::copiar($tensor, $rostroAlineado);

        $vector = $this->sesion->runWithOrtValues(null, [$this->nombreEntrada => $tensor])[0]->toObject()[0];
        $norma = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector)));

        return array_map(fn ($v) => $v / $norma, $vector);
    }
}
