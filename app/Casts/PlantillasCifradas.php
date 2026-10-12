<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Str;

/**
 * Plantillas faciales (lista de vectores) cifradas con una llave dedicada (config facial.llave);
 * sin ella, con APP_KEY. Así un respaldo de la base no expone datos biométricos.
 *
 * @implements CastsAttributes<list<list<float>>|null, list<list<float>>|null>
 */
class PlantillasCifradas implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : json_decode(self::encriptador()->decryptString($value), true);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::encriptador()->encryptString(json_encode($value));
    }

    private static function encriptador(): Encrypter
    {
        $llave = config('facial.llave') ?: config('app.key');

        if (Str::startsWith($llave, 'base64:')) {
            $llave = base64_decode(Str::after($llave, 'base64:'));
        }

        return new Encrypter($llave, config('app.cipher'));
    }
}
