<?php

namespace App\Servicios\Facial;

use OnnxRuntime\ElementType;
use OnnxRuntime\InferenceSession;
use OnnxRuntime\OrtValue;

/**
 * Detector YuNet (OpenCV Zoo, MIT). Devuelve cajas y 5 puntos faciales en coordenadas de la imagen original.
 * La decodificación replica la de cv::FaceDetectorYN.
 */
final class DetectorRostro
{
    private const PASOS = [8, 16, 32];

    /**
     * Lado máximo de la imagen dentro de la entrada del modelo. Reducirlo acelera la conversión de píxeles
     * (lo caro en PHP; la inferencia tarda ~5 ms), pero se probó: a 480 px los puntos pierden precisión
     * y la similitud de la misma persona baja de 0.91 a 0.82; a 320 px se pierden rostros.
     */
    private const LADO_IMAGEN = 640;

    private const UMBRAL_TRASLAPE = 0.3;

    private readonly string $nombreEntrada;

    /** @var array{0: int, 1: int}|null ancho y alto fijos del modelo, si los tiene */
    private readonly ?array $tamanoFijo;

    public function __construct(
        private readonly InferenceSession $sesion,
        private readonly float $confianzaMinima,
    ) {
        $entrada = $sesion->inputs()[0];
        $this->nombreEntrada = $entrada['name'];

        $forma = $entrada['shape'];
        $this->tamanoFijo = is_int($forma[2] ?? null) && $forma[2] > 0 && is_int($forma[3] ?? null) && $forma[3] > 0
            ? [$forma[3], $forma[2]]
            : null;
    }

    /**
     * @return list<RostroDetectado> de mayor a menor confianza
     */
    public function detectar(ImagenRgb $imagen): array
    {
        $ancho = $imagen->ancho();
        $alto = $imagen->alto();
        $escala = self::LADO_IMAGEN / max($ancho, $alto);

        if ($this->tamanoFijo !== null) {
            $escala = min($escala, $this->tamanoFijo[0] / $ancho, $this->tamanoFijo[1] / $alto);
        }

        $anchoImagen = max(1, (int) round($ancho * $escala));
        $altoImagen = max(1, (int) round($alto * $escala));

        // Sin tamaño fijo, la entrada sólo necesita ser múltiplo de 32.
        [$anchoEntrada, $altoEntrada] = $this->tamanoFijo
            ?? [(int) ceil($anchoImagen / 32) * 32, (int) ceil($altoImagen / 32) * 32];

        $reducida = imagecreatetruecolor($anchoImagen, $altoImagen);
        imagecopyresampled($reducida, $imagen->gd, 0, 0, 0, 0, $anchoImagen, $altoImagen, $ancho, $alto);

        $salidas = $this->ejecutar($reducida, $anchoImagen, $altoImagen, $anchoEntrada, $altoEntrada);
        $candidatos = [];

        foreach (self::PASOS as $paso) {
            $columnas = intdiv($anchoEntrada, $paso);
            // Las filas debajo de la imagen sólo contienen relleno.
            $filas = min(intdiv($altoEntrada, $paso), (int) ceil($altoImagen / $paso) + 1);
            $cls = $salidas["cls_{$paso}"];
            $obj = $salidas["obj_{$paso}"];
            $caja = $salidas["bbox_{$paso}"];
            $kps = $salidas["kps_{$paso}"];

            for ($fila = 0; $fila < $filas; $fila++) {
                for ($columna = 0; $columna < $columnas; $columna++) {
                    $i = $fila * $columnas + $columna;
                    $confianza = sqrt(self::acotar($cls[$i][0]) * self::acotar($obj[$i][0]));

                    if ($confianza < $this->confianzaMinima) {
                        continue;
                    }

                    $cx = ($columna + $caja[$i][0]) * $paso;
                    $cy = ($fila + $caja[$i][1]) * $paso;
                    $w = exp($caja[$i][2]) * $paso;
                    $h = exp($caja[$i][3]) * $paso;

                    $puntos = [];
                    for ($p = 0; $p < 5; $p++) {
                        $puntos[] = [
                            ($kps[$i][2 * $p] + $columna) * $paso / $escala,
                            ($kps[$i][2 * $p + 1] + $fila) * $paso / $escala,
                        ];
                    }

                    $candidatos[] = new RostroDetectado(
                        [($cx - $w / 2) / $escala, ($cy - $h / 2) / $escala, $w / $escala, $h / $escala],
                        $puntos,
                        $confianza,
                    );
                }
            }
        }

        return self::suprimirTraslapes($candidatos);
    }

    /**
     * Arma la entrada (imagen arriba a la izquierda, resto en ceros) y ejecuta el modelo.
     *
     * @return array<string, list<list<float>>> salida por nombre, sin la dimensión de lote
     */
    private function ejecutar(\GdImage $imagen, int $anchoImagen, int $altoImagen, int $ancho, int $alto): array
    {
        // YuNet espera BGR, planos separados, valores 0–255 sin normalizar.
        $rellenoFila = str_repeat("\0", ($ancho - $anchoImagen) * 4);
        $planos = ['', '', ''];

        for ($y = 0; $y < $altoImagen; $y++) {
            $azul = $verde = $rojo = [];

            for ($x = 0; $x < $anchoImagen; $x++) {
                $color = imagecolorat($imagen, $x, $y);
                $azul[] = $color & 0xFF;
                $verde[] = ($color >> 8) & 0xFF;
                $rojo[] = ($color >> 16) & 0xFF;
            }

            $planos[0] .= pack('g*', ...$azul).$rellenoFila;
            $planos[1] .= pack('g*', ...$verde).$rellenoFila;
            $planos[2] .= pack('g*', ...$rojo).$rellenoFila;
        }

        $filasVacias = str_repeat("\0", ($alto - $altoImagen) * $ancho * 4);

        $tensor = OrtValue::fromShapeAndType([1, 3, $alto, $ancho], ElementType::Float);
        TensorBinario::escribir($tensor, $planos[0].$filasVacias.$planos[1].$filasVacias.$planos[2].$filasVacias);

        $nombres = array_column($this->sesion->outputs(), 'name');
        $valores = $this->sesion->runWithOrtValues($nombres, [$this->nombreEntrada => $tensor]);

        $salidas = [];
        foreach ($nombres as $indice => $nombre) {
            $salidas[$nombre] = $valores[$indice]->toObject()[0];
        }

        return $salidas;
    }

    private static function acotar(float $valor): float
    {
        return max(0.0, min(1.0, $valor));
    }

    /**
     * @param  list<RostroDetectado>  $candidatos
     * @return list<RostroDetectado>
     */
    private static function suprimirTraslapes(array $candidatos): array
    {
        usort($candidatos, fn ($a, $b) => $b->confianza <=> $a->confianza);
        $elegidos = [];

        foreach ($candidatos as $candidato) {
            foreach ($elegidos as $elegido) {
                if (self::traslape($candidato->caja, $elegido->caja) > self::UMBRAL_TRASLAPE) {
                    continue 2;
                }
            }
            $elegidos[] = $candidato;
        }

        return $elegidos;
    }

    private static function traslape(array $a, array $b): float
    {
        $ancho = min($a[0] + $a[2], $b[0] + $b[2]) - max($a[0], $b[0]);
        $alto = min($a[1] + $a[3], $b[1] + $b[3]) - max($a[1], $b[1]);

        if ($ancho <= 0 || $alto <= 0) {
            return 0.0;
        }

        $interseccion = $ancho * $alto;

        return $interseccion / ($a[2] * $a[3] + $b[2] * $b[3] - $interseccion);
    }
}
