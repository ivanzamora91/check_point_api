<?php

namespace App\Enums;

enum EstatusCuenta: string
{
    case Activa = 'activa';
    case EnGracia = 'en_gracia';
    case Suspendida = 'suspendida';
    case Cancelada = 'cancelada';

    public function permiteOperar(): bool
    {
        return $this === self::Activa || $this === self::EnGracia;
    }
}
