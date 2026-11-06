<?php

namespace App\Servicios\Facial;

use App\Exceptions\ErrorNegocio;
use OnnxRuntime\InferenceSession;
use RuntimeException;

/**
 * Reconocimiento facial dentro de PHP: YuNet (detección) + SFace (plantilla) vía ONNX Runtime (FFI).
 * Los modelos se cargan una sola vez por proceso (singleton); con Octane quedan en memoria.
 */
final class MotorFacialOnnx implements ProveedorFacial
{
    private ?DetectorRostro $detector = null;

    private ?ExtractorPlantilla $extractor = null;

    public function __construct(
        private readonly array $configuracion,
        private readonly AlineadorRostro $alineador = new AlineadorRostro,
    ) {}

    public function analizar(string $imagen): AnalisisRostro
    {
        $inicio = hrtime(true);

        $imagenRgb = ImagenRgb::desdeBytes($imagen);
        $rostro = $this->rostroPrincipal($this->detector()->detectar($imagenRgb));
        $plantilla = $this->extractor()->extraer($this->alineador->alinear($imagenRgb, $rostro));

        return new AnalisisRostro($plantilla, $rostro, (hrtime(true) - $inicio) / 1e6);
    }

    public function detectar(string $imagen): RostroDetectado
    {
        return $this->rostroPrincipal($this->detector()->detectar(ImagenRgb::desdeBytes($imagen)));
    }

    public function similitud(array $plantillaA, array $plantillaB): float
    {
        $producto = 0.0;

        foreach ($plantillaA as $i => $valor) {
            $producto += $valor * $plantillaB[$i];
        }

        return $producto;
    }

    /**
     * Exige un solo rostro claro: rechaza la foto si hay otro rostro de tamaño comparable.
     *
     * @param  list<RostroDetectado>  $rostros
     */
    private function rostroPrincipal(array $rostros): RostroDetectado
    {
        if ($rostros === []) {
            throw new ErrorNegocio('ROSTRO_NO_DETECTADO', 'No se detectó ningún rostro. Mire de frente a la cámara con buena luz.', 422);
        }

        usort($rostros, fn ($a, $b) => $b->ladoMenor() <=> $a->ladoMenor());
        $principal = $rostros[0];

        if (isset($rostros[1]) && $rostros[1]->ladoMenor() >= $principal->ladoMenor() * 0.5) {
            throw new ErrorNegocio('VARIOS_ROSTROS', 'Se detectó más de una persona. Sólo debe aparecer una persona en la foto.', 422);
        }

        if ($principal->ladoMenor() < $this->configuracion['tamano_minimo_rostro']) {
            throw new ErrorNegocio('ROSTRO_PEQUENO', 'El rostro está muy lejos. Acérquese a la cámara.', 422);
        }

        return $principal;
    }

    private function detector(): DetectorRostro
    {
        return $this->detector ??= new DetectorRostro(
            $this->sesion('detector'),
            $this->configuracion['confianza_deteccion'],
        );
    }

    private function extractor(): ExtractorPlantilla
    {
        return $this->extractor ??= new ExtractorPlantilla($this->sesion('reconocimiento'));
    }

    private function sesion(string $modelo): InferenceSession
    {
        if (! extension_loaded('ffi')) {
            throw new RuntimeException('El reconocimiento facial requiere la extensión FFI de PHP (extension=ffi).');
        }

        $archivo = $this->configuracion['modelos'][$modelo]['archivo'];

        if (! is_file($archivo)) {
            throw new RuntimeException("Falta el modelo facial [{$archivo}]. Ejecute: php artisan facial:descargar-modelos");
        }

        return new InferenceSession($archivo);
    }
}
