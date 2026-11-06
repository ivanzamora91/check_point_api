<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Códigos de un solo uso para vincular dispositivos (kioscos, agentes de Microsip). */
final class CodigoVinculacion
{
    /** Sin 0/O ni 1/I para dictarlo sin confusiones. */
    private const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * "K7Q2-M9XD": 8 caracteres en dos bloques.
     *
     * @return array{codigo: string, hash: string}
     */
    public static function generar(): array
    {
        $codigo = '';
        for ($i = 0; $i < 8; $i++) {
            $codigo .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        }

        return ['codigo' => substr($codigo, 0, 4).'-'.substr($codigo, 4), 'hash' => hash('sha256', $codigo)];
    }

    /** Hash de lo que escribió la persona: sin espacios ni guiones y en mayúsculas. */
    public static function hash(string $entrada): string
    {
        return hash('sha256', Str::upper(str_replace([' ', '-'], '', $entrada)));
    }
}
