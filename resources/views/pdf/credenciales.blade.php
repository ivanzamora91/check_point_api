<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Credenciales {{ $empresa->nombre }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #14181f; }
        h1 { font-size: 11pt; margin: 0 0 2mm; }
        .nota { color: #5b6472; font-size: 8pt; margin: 0 0 5mm; }
        table.rejilla { width: 100%; border-collapse: separate; border-spacing: 4mm 4mm; margin: -4mm; }
        td.tarjeta {
            width: 50%; height: 50mm; vertical-align: top; padding: 4mm 5mm;
            border: 1px dashed #9aa4b2; border-radius: 3mm;
        }
        .marca { font-size: 10pt; font-weight: bold; color: #0f6e66; }
        .empresa { color: #5b6472; font-size: 8pt; }
        .nombre { font-size: 10pt; font-weight: bold; margin-top: 3mm; }
        .area { color: #5b6472; font-size: 8pt; }
        .etiqueta { color: #5b6472; font-size: 7pt; text-transform: uppercase; letter-spacing: .5px; margin-top: 3mm; }
        .valor { font-family: DejaVu Sans Mono, monospace; font-size: 13pt; font-weight: bold; letter-spacing: 1px; }
        .pie { color: #5b6472; font-size: 7pt; margin-top: 3mm; }
        .salto { page-break-after: always; }
    </style>
</head>
<body>
@foreach (array_chunk($resultados, 8) as $pagina)
    <h1>Credenciales de acceso · {{ $empresa->nombre }}</h1>
    <p class="nota">Recorte cada tarjeta y entréguela en mano. Documento confidencial: destrúyalo después de repartirlo.</p>

    <table class="rejilla">
        @foreach (array_chunk($pagina, 2) as $fila)
            <tr>
                @foreach ($fila as $credencial)
                    <td class="tarjeta">
                        <div class="marca">Check Point</div>
                        <div class="empresa">{{ $empresa->nombre }}</div>
                        <div class="nombre">{{ $credencial['nombre'] }}</div>
                        <div class="area">
                            No. {{ $credencial['numero_empleado'] }}{{ $credencial['departamento'] ? ' · '.$credencial['departamento'] : '' }}
                        </div>
                        <div class="etiqueta">Código de acceso</div>
                        <div class="valor">{{ $credencial['codigo'] }}</div>
                        <div class="etiqueta">Contraseña</div>
                        <div class="valor">{{ $credencial['contrasena'] }}</div>
                        <div class="pie">
                            Ingrese en la app Check Point.{{ $requiereCambio ? ' Se le pedirá cambiar la contraseña la primera vez.' : '' }}
                        </div>
                    </td>
                @endforeach
                @if (count($fila) === 1)
                    <td></td>
                @endif
            </tr>
        @endforeach
    </table>

    @if (! $loop->last)
        <div class="salto"></div>
    @endif
@endforeach
</body>
</html>
