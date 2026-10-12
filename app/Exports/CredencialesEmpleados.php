<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

/**
 * Lista de credenciales de un lote (todo como texto para no perder ceros a la izquierda).
 */
class CredencialesEmpleados extends StringValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings
{
    /** @param  list<array<string, ?string>>  $resultados */
    public function __construct(private readonly array $resultados) {}

    public function headings(): array
    {
        return ['Número', 'Nombre', 'Departamento', 'Puesto', 'Código de acceso', 'Contraseña'];
    }

    public function array(): array
    {
        return array_map(fn (array $r) => [
            $r['numero_empleado'], $r['nombre'], $r['departamento'], $r['puesto'], $r['codigo'], $r['contrasena'],
        ], $this->resultados);
    }
}
