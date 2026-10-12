<?php

namespace App\Support;

/**
 * Reglas de validación reutilizables.
 */
final class Reglas
{
    /** RFC de persona moral (12) o física (13). */
    public const RFC = 'regex:/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/iu';

    /** Clave de empresa: forma parte del código de acceso de los empleados (p. ej. IBS0123). */
    public const CLAVE_EMPRESA = 'regex:/^[A-Z0-9]{3,6}$/i';

    /** Número de empleado: también forma parte del código de acceso. */
    public const NUMERO_EMPLEADO = 'regex:/^[A-Z0-9]{1,15}$/i';

    public const PATRON_CURP = '/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/';

    public const CURP = 'regex:'.self::PATRON_CURP.'i';

    public const NSS = 'regex:/^\d{11}$/';
}
