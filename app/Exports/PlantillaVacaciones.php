<?php

namespace App\Exports;

use App\Servicios\ServicioCargaVacaciones;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** Plantilla de la carga inicial de saldos de vacaciones, con dos renglones de ejemplo. */
class PlantillaVacaciones implements FromArray, ShouldAutoSize, WithHeadings
{
    public function headings(): array
    {
        return ServicioCargaVacaciones::COLUMNAS;
    }

    public function array(): array
    {
        return [
            ['0001', 2, 14, 10, ''],
            ['0001', 3, 16, 0, ''],
        ];
    }
}
