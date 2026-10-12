<?php

namespace App\Servicios\Facial;

use App\Exceptions\ErrorNegocio;
use GdImage;

/**
 * Imagen decodificada con GD, ya orientada según EXIF y reducida a un tamaño de trabajo.
 */
final class ImagenRgb
{
    /** Las fotos de celular (4000 px) se reducen: el rostro no necesita más detalle y acelera todo. */
    private const LADO_MAXIMO = 1280;

    private function __construct(public readonly GdImage $gd) {}

    public static function desdeBytes(string $bytes): self
    {
        $gd = $bytes === '' ? false : @imagecreatefromstring($bytes);

        if ($gd === false) {
            throw new ErrorNegocio('IMAGEN_INVALIDA', 'La imagen no es válida. Use una foto JPG o PNG.', 422);
        }

        if (! imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }

        $gd = self::corregirOrientacion($gd, $bytes);

        return new self(self::reducir($gd));
    }

    public function ancho(): int
    {
        return imagesx($this->gd);
    }

    public function alto(): int
    {
        return imagesy($this->gd);
    }

    private static function corregirOrientacion(GdImage $gd, string $bytes): GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $gd;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $orientacion = (int) ($exif['Orientation'] ?? 1);

        // imagerotate gira en sentido antihorario.
        $girada = match ($orientacion) {
            3, 4 => imagerotate($gd, 180, 0),
            6, 5 => imagerotate($gd, -90, 0),
            8, 7 => imagerotate($gd, 90, 0),
            default => $gd,
        };

        if (in_array($orientacion, [2, 4, 5, 7], true)) {
            imageflip($girada, IMG_FLIP_HORIZONTAL);
        }

        return $girada;
    }

    private static function reducir(GdImage $gd): GdImage
    {
        $ancho = imagesx($gd);
        $alto = imagesy($gd);
        $escala = self::LADO_MAXIMO / max($ancho, $alto);

        if ($escala >= 1) {
            return $gd;
        }

        $nuevoAncho = (int) round($ancho * $escala);
        $nuevoAlto = (int) round($alto * $escala);
        $reducida = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        imagecopyresampled($reducida, $gd, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);

        return $reducida;
    }
}
