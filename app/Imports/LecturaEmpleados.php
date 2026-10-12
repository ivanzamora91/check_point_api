<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\WithCalculatedFormulas;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Lee la primera hoja con la fila 1 como encabezados (normalizados a slug: "Número de empleado" → numero_de_empleado).
 * La validación y el guardado viven en ServicioImportacionEmpleados.
 */
class LecturaEmpleados implements WithCalculatedFormulas, WithHeadingRow {}
