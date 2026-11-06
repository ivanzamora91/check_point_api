@php($logo = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/marca-kron.png'))))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $titulo }}</title>
    <style>
        @page { margin: 18mm 12mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #1e1e20; }
        table.encabezado { width: auto; border-collapse: collapse; margin-bottom: 6px; }
        table.encabezado td { padding: 0; border: 0; vertical-align: middle; }
        .logo { width: 18px; height: 18px; margin-right: 5px; }
        .marca { font-size: 10px; font-weight: bold; }
        .marca span { color: #d9711a; }
        h1 { font-size: 14px; margin: 0 0 2px; }
        .meta { color: #6e6e73; margin-bottom: 8px; font-size: 8px; }
        table.datos { width: 100%; border-collapse: collapse; }
        th { background: #1e1e20; color: #ecebe8; text-align: left; padding: 4px 3px; border-bottom: 2px solid #f08a24; }
        td { padding: 3px; border-bottom: 1px solid #e6e4e0; vertical-align: top; }
        tbody tr:nth-child(even) td { background: #faf9f7; }
        .derecha { text-align: right; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .pie { position: fixed; bottom: -10mm; left: 0; right: 0; color: #6e6e73; font-size: 7px; }
        .truncado { color: #7a5b00; margin-top: 6px; }
    </style>
</head>
<body>
    <div class="pie">Kron · {{ $empresas }} · generado {{ $generado }} por {{ $usuario }}</div>

    <table class="encabezado">
        <tr>
            <td><img class="logo" src="{{ $logo }}" alt=""></td>
            <td class="marca"><span>Kron</span></td>
        </tr>
    </table>
    <h1>{{ $titulo }}</h1>
    <div class="meta">
        {{ $empresas }} · Periodo {{ $periodo }}@if ($filtros) · {{ $filtros }}@endif · {{ count($filas) }} registro(s)
    </div>

    <table class="datos">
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
