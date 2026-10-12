<?php

namespace App\Exports;

use App\Servicios\ServicioImportacionEmpleados;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Plantilla de importación con una fila de ejemplo. Todas las celdas como texto para que Excel
 * no convierta "0001" en 1 ni la CURP o el NSS en números.
 */
class PlantillaEmpleados extends StringValueBinder implements FromArray, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings
{
    public function headings(): array
    {
        return ServicioImportacionEmpleados::COLUMNAS;
    }

    public function array(): array
    {
        return [[
            '0001', 'María', 'López', 'Hernández', '15/01/2026',
            'Producción', 'Operador', '', 'LOHM900101MDFPRR09', 'LOHM900101AB1', '12345678901', 'maria@ejemplo.com', '5512345678',
        ]];
    }

    public function columnFormats(): array
    {
        return array_fill_keys(range('A', 'M'), NumberFormat::FORMAT_TEXT);
    }
}
