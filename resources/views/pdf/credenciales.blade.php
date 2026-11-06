@php($logo = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/marca-kron.png'))))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Credenciales {{ $empresa->nombre }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1e1e20; }
        h1 { font-size: 11pt; margin: 0 0 2mm; }
        .nota { color: #6e6e73; font-size: 8pt; margin: 0 0 5mm; }
        table.rejilla { width: 100%; border-collapse: separate; border-spacing: 4mm 4mm; margin: -4mm; }
        td.tarjeta {
            width: 50%; height: 50mm; vertical-align: top; padding: 4mm 5mm;
            border: 1px dashed #a3a2a0; border-top: 2.5mm solid #1e1e20; border-radius: 3mm;
        }
        table.cabecera { border-collapse: collapse; }
        table.cabecera td { padding: 0; vertical-align: middle; }
        .logo { width: 8mm; height: 8mm; margin-right: 2mm; }
        .marca { font-size: 11pt; font-weight: bold; color: #1e1e20; }
        .marca span { color: #d9711a; }
        .empresa { color: #6e6e73; font-size: 8pt; }
        .nombre { font-size: 10pt; font-weight: bold; margin-top: 3mm; }
        .area { color: #6e6e73; font-size: 8pt; }
        .etiqueta { color: #6e6e73; font-size: 7pt; margin-top: 3mm; }
        .valor { font-family: DejaVu Sans Mono, monospace; font-size: 13pt; font-weight: bold; letter-spacing: 1px; }
        .valor.codigo { color: #b4560c; }
        .pie { color: #6e6e73; font-size: 7pt; margin-top: 3mm; }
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
                        <table class="cabecera">
                            <tr>
                                <td><img class="logo" src="{{ $logo }}" alt=""></td>
                                <td>
                                    <div class="marca"><span>Kron</span></div>
                                    <div class="empresa">{{ $empresa->nombre }}</div>
                                </td>
                            </tr>
                        </table>
                        <div class="nombre">{{ $credencial['nombre'] }}</div>
                        <div class="area">
                            No. {{ $credencial['numero_empleado'] }}{{ $credencial['departamento'] ? ' · '.$credencial['departamento'] : '' }}
                        </div>
                        <div class="etiqueta">Código de acceso</div>
                        <div class="valor codigo">{{ $credencial['codigo'] }}</div>
                        <div class="etiqueta">Contraseña</div>
                        <div class="valor">{{ $credencial['contrasena'] }}</div>
                        <div class="pie">
                            Ingrese en la app Kron.{{ $requiereCambio ? ' Se le pedirá cambiar la contraseña la primera vez.' : '' }}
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
