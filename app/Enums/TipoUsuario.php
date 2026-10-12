<?php

namespace App\Enums;

enum TipoUsuario: string
{
    /** Administrador de la plataforma (equipo IBS). */
    case Sistema = 'sistema';

    /** Administrador de la cuenta contratante; acceso total a las empresas de su cuenta. */
    case Cuenta = 'cuenta';

    /** Usuario administrativo del cliente; sus permisos dependen de roles y empresas asignadas. */
    case Operativo = 'operativo';

    /** Empleado que ingresa con código de acceso. */
    case Empleado = 'empleado';
}
