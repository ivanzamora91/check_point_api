<?php

namespace App\Servicios\Facial;

/**
 * Recorta y alinea el rostro a 112×112 llevando sus 5 puntos a la plantilla de referencia de SFace
 * (transformación de similitud: rotación + escala + traslación, igual que OpenCV FaceRecognizerSF).
 */
final class AlineadorRostro
{
    public const LADO = 112;

    /** Posición estándar de ojo der., ojo izq., nariz, comisura der., comisura izq. en 112×112. */
    private const REFERENCIA = [
        [38.2946, 51.6963],
        [73.5318, 51.5014],
        [56.0252, 71.7366],
        [41.5493, 92.3655],
        [70.7299, 92.2041],
    ];

    /**
     * @return list<float> tensor 3×112×112 en orden RGB, valores 0–255 (entrada de SFace)
     */
    public function alinear(ImagenRgb $imagen, RostroDetectado $rostro): array
    {
        [$a, $b, $tx, $ty] = self::estimarSimilitud($rostro->puntos, self::REFERENCIA);

        // Inversa de [[a, -b], [b, a]]: para cada píxel destino se busca su origen.
        $det = $a * $a + $b * $b;
        $ia = $a / $det;
        $ib = $b / $det;

        $gd = $imagen->gd;
        $ancho = $imagen->ancho();
        $alto = $imagen->alto();
        $plano = self::LADO * self::LADO;
        $tensor = array_fill(0, 3 * $plano, 0.0);

        for ($v = 0; $v < self::LADO; $v++) {
            for ($u = 0; $u < self::LADO; $u++) {
                $dx = $u - $tx;
                $dy = $v - $ty;
                $x = $ia * $dx + $ib * $dy;
                $y = -$ib * $dx + $ia * $dy;

                [$r, $g, $bl] = self::muestrearBilineal($gd, $x, $y, $ancho, $alto);

                $i = $v * self::LADO + $u;
                $tensor[$i] = $r;
                $tensor[$plano + $i] = $g;
                $tensor[2 * $plano + $i] = $bl;
            }
        }

        return $tensor;
    }

    /**
     * Similitud por mínimos cuadrados que lleva $origen a $destino.
     *
     * @return array{0: float, 1: float, 2: float, 3: float} a, b, tx, ty con x' = a·x − b·y + tx, y' = b·x + a·y + ty
     */
    public static function estimarSimilitud(array $origen, array $destino): array
    {
        $n = count($origen);
        $mox = $moy = $mdx = $mdy = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $mox += $origen[$i][0] / $n;
            $moy += $origen[$i][1] / $n;
            $mdx += $destino[$i][0] / $n;
            $mdy += $destino[$i][1] / $n;
        }

        $numA = $numB = $den = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $ox = $origen[$i][0] - $mox;
            $oy = $origen[$i][1] - $moy;
            $dx = $destino[$i][0] - $mdx;
            $dy = $destino[$i][1] - $mdy;

            $numA += $ox * $dx + $oy * $dy;
            $numB += $ox * $dy - $oy * $dx;
            $den += $ox * $ox + $oy * $oy;
        }

        $a = $numA / $den;
        $b = $numB / $den;

        return [$a, $b, $mdx - ($a * $mox - $b * $moy), $mdy - ($b * $mox + $a * $moy)];
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private static function muestrearBilineal(\GdImage $gd, float $x, float $y, int $ancho, int $alto): array
    {
        $x0 = (int) floor($x);
        $y0 = (int) floor($y);
        $fx = $x - $x0;
        $fy = $y - $y0;

        $r = $g = $b = 0.0;

        foreach ([[0, 0, (1 - $fx) * (1 - $fy)], [1, 0, $fx * (1 - $fy)], [0, 1, (1 - $fx) * $fy], [1, 1, $fx * $fy]] as [$ox, $oy, $peso]) {
            $px = $x0 + $ox;
            $py = $y0 + $oy;

            // Fuera de la imagen cuenta como negro (borde constante, como OpenCV).
            if ($peso === 0.0 || $px < 0 || $py < 0 || $px >= $ancho || $py >= $alto) {
                continue;
            }

            $color = imagecolorat($gd, $px, $py);
            $r += (($color >> 16) & 0xFF) * $peso;
            $g += (($color >> 8) & 0xFF) * $peso;
            $b += ($color & 0xFF) * $peso;
        }

        return [$r, $g, $b];
    }
}
