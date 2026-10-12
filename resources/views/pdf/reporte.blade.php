<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $titulo }}</title>
    <style>
        @page { margin: 18mm 12mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #14181f; }
        h1 { font-size: 14px; margin: 0 0 2px; }
        .meta { color: #5b6472; margin-bottom: 8px; font-size: 8px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #e3f2f0; color: #0f6e66; text-align: left; padding: 4px 3px; border-bottom: 1px solid #0f6e66; }
        td { padding: 3px; border-bottom: 1px solid #e2e5ea; vertical-align: top; }
        .derecha { text-align: right; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .pie { position: fixed; bottom: -10mm; left: 0; right: 0; color: #5b6472; font-size: 7px; }
        .truncado { color: #8a5a00; margin-top: 6px; }
    </style>
</head>
<body>
    <div class="pie">Check Point · {{ $empresas }} · generado {{ $generado }} por {{ $usuario }}</div>

    <h1>{{ $titulo }}</h1>
    <div class="meta">
        {{ $empresas }} · Periodo {{ $periodo }}@if ($filtros) · {{ $filtros }}@endif · {{ count($filas) }} registro(s)
    </div>

    <table>
        <thead>
            <tr>
                @foreach ($columnas as [$etiqueta, $tipo])
                    <th class="{{ in_array($tipo, ['numero', 'duracion']) ? 'derecha' : '' }}">{{ $etiqueta }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($filas as $fila)
                <tr>
                    @foreach ($columnas as $clave => [$etiqueta, $tipo])
                        <td class="{{ in_array($tipo, ['numero', 'duracion']) ? 'derecha' : '' }}">{{ $fila[$clave] }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($truncado)
        <p class="truncado">El reporte se cortó en {{ count($filas) }} registros: use un periodo o filtros más acotados.</p>
    @endif
</body>
</html>
