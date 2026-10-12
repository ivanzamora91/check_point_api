<?php

namespace App\Servicios;

class GeneradorContrasena
{
    /** Sin caracteres que se confunden al dictar o leer: 0/O, 1/l/I. */
    private const MAYUSCULAS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const MINUSCULAS = 'abcdefghijkmnpqrstuvwxyz';

    private const DIGITOS = '23456789';

    /**
     * Contraseña temporal para administradores (se pide cambiarla al primer ingreso).
     * Ejemplo: "Hq7m-Rt4x-Kp9z".
     */
    public function temporal(): string
    {
        $bloques = [];

        for ($i = 0; $i < 3; $i++) {
            $bloques[] = self::caracter(self::MAYUSCULAS)
                .self::caracter(self::MINUSCULAS)
                .self::caracter(self::DIGITOS)
                .self::caracter(self::MINUSCULAS);
        }

        return implode('-', $bloques);
    }

    /** Palabras cortas, sin acentos ni ñ, fáciles de leer y teclear en el celular. */
    private const PALABRAS = [
        'Agua', 'Alba', 'Arco', 'Arena', 'Aroma', 'Barco', 'Bosque', 'Brisa', 'Cafe', 'Calma',
        'Campo', 'Cedro', 'Cielo', 'Cima', 'Coral', 'Cuarzo', 'Delta', 'Duna', 'Faro', 'Fresa',
        'Fuego', 'Gato', 'Girasol', 'Gota', 'Hoja', 'Isla', 'Jade', 'Jardin', 'Lago', 'Lima',
        'Lince', 'Luna', 'Lluvia', 'Mango', 'Mar', 'Menta', 'Miel', 'Monte', 'Musgo', 'Nube',
        'Nieve', 'Nogal', 'Oasis', 'Ola', 'Olivo', 'Oro', 'Palma', 'Panda', 'Perla', 'Pino',
        'Playa', 'Puma', 'Rayo', 'Rio', 'Roble', 'Roca', 'Rosa', 'Salvia', 'Selva', 'Sol',
        'Tigre', 'Trigo', 'Tulipan', 'Uva', 'Valle', 'Venado', 'Viento', 'Volcan', 'Zafiro', 'Zorro',
    ];

    /**
     * Contraseña sencilla para empleados: palabra + 4 dígitos ("Luna4821").
     * Es fácil de dictar; la protegen el bloqueo tras 5 intentos y el límite de peticiones.
     */
    public function sencilla(): string
    {
        return self::PALABRAS[random_int(0, count(self::PALABRAS) - 1)]
            .str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    private static function caracter(string $alfabeto): string
    {
        return $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
}
