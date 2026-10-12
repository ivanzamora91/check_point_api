<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Cualquier reporte a Excel. Las horas y duraciones ("08:05", "8:45") se guardan como texto para que
 * Excel no las convierta; los números quedan como números.
 */
class ReporteExcel extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<string, array{0: string, 1: string}>  $columnas
     * @param  list<array<string, mixed>>  $filas
     */
    public function __construct(
        private readonly string $titulo,
        private readonly array $columnas,
        private readonly array $filas,
    ) {}

    public function title(): string
    {
        return mb_substr($this->titulo, 0, 31);
    }

    /**
     * Anchos calculados con el encabezado y una muestra de filas: el autoajuste de PhpSpreadsheet recorre
     * cada celda y con miles de filas tarda decenas de segundos.
     */
    public function columnWidths(): array
    {
        $anchos = [];
        $muestra = array_slice($this->filas, 0, 300);

        foreach (array_keys($this->columnas) as $i => $clave) {
            $largo = max(mb_strlen($this->columnas[$clave][0]), ...array_map(fn ($f) => mb_strlen((string) ($f[$clave] ?? '')), $muestra ?: [[]]));
            $anchos[Coordinate::stringFromColumnIndex($i + 1)] = min(60, $largo + 2);
        }

        return $anchos;
    }

    public function headings(): array
    {
        return array_column($this->columnas, 0);
    }

    public function array(): array
    {
        return array_map(fn (array $fila) => array_values($fila), $this->filas);
    }

    public function styles(Worksheet $hoja): array
    {
        $hoja->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    public function bindValue(Cell $celda, $valor): bool
    {
        if (is_string($valor)) {
            $celda->setValueExplicit($valor, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($celda, $valor);
    }
}
