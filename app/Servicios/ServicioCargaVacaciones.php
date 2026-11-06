<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\PeriodoVacaciones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use Throwable;

/**
 * Carga inicial del saldo de vacaciones (plan, sección 14.3): un renglón por empleado y aniversario con los días
 * otorgados y los ya tomados a la fecha de corte. Todo o nada; vuelve a cargar un aniversario lo reemplaza.
 */
class ServicioCargaVacaciones
{
    public const COLUMNAS = ['numero_empleado', 'aniversario', 'dias_otorgados', 'dias_tomados', 'fecha_caducidad'];

    private const ALIAS = [
        'numero_de_empleado' => 'numero_empleado', 'no_empleado' => 'numero_empleado', 'numero' => 'numero_empleado',
        'anio' => 'aniversario', 'ano' => 'aniversario', 'anios' => 'aniversario', 'otorgados' => 'dias_otorgados',
        'dias' => 'dias_otorgados', 'tomados' => 'dias_tomados', 'disfrutados' => 'dias_tomados', 'caducidad' => 'fecha_caducidad',
    ];

    /**
     * @param  list<array<string, mixed>>  $filas  con encabezados (slug)
     * @return array{validas: int, errores: list<array{fila: int, campo: string, mensaje: string}>, cargados?: int}
     */
    public function cargar(Empresa $empresa, array $filas, bool $soloValidar): array
    {
        $filas = collect($filas)
            ->map(function (array $fila) {
                $normal = array_fill_keys(self::COLUMNAS, null);
                foreach ($fila as $clave => $valor) {
                    $clave = self::ALIAS[$clave] ?? $clave;
                    if (array_key_exists($clave, $normal)) {
                        $normal[$clave] = is_string($valor) ? trim($valor) : $valor;
                    }
                }

                return $normal;
            })
            ->mapWithKeys(fn ($f, $i) => [$i + 2 => $f])
            ->reject(fn ($f) => collect($f)->filter(fn ($v) => $v !== null && $v !== '')->isEmpty());

        if ($filas->isEmpty()) {
            throw new ErrorNegocio('ARCHIVO_VACIO', 'El archivo no tiene renglones con datos.', 422);
        }

        $empleados = Empleado::where('empresa_id', $empresa->id)->get()->keyBy(fn (Empleado $e) => Str::upper($e->numero_empleado));
        $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();
        $errores = [];
        $validos = [];
        $vistos = [];

        foreach ($filas as $n => $f) {
            $numero = Str::upper((string) $f['numero_empleado']);
            $empleado = $empleados->get($numero);
            $antes = count($errores);

            if (! $empleado) {
                $errores[] = ['fila' => $n, 'campo' => 'numero_empleado', 'mensaje' => "No existe el empleado {$numero}."];
            }
            $aniversario = filter_var($f['aniversario'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
            if ($aniversario === false) {
                $errores[] = ['fila' => $n, 'campo' => 'aniversario', 'mensaje' => 'Aniversario inválido (años cumplidos, de 1 a 60).'];
            }
            $otorgados = is_numeric($f['dias_otorgados']) ? (float) $f['dias_otorgados'] : null;
            if ($otorgados === null || $otorgados < 0 || $otorgados > 366) {
                $errores[] = ['fila' => $n, 'campo' => 'dias_otorgados', 'mensaje' => 'Días otorgados inválidos.'];
            }
            $tomados = blank($f['dias_tomados']) ? 0.0 : (is_numeric($f['dias_tomados']) ? (float) $f['dias_tomados'] : null);
            if ($tomados === null || $tomados < 0 || ($otorgados !== null && $tomados > $otorgados)) {
                $errores[] = ['fila' => $n, 'campo' => 'dias_tomados', 'mensaje' => 'Días tomados inválidos (de 0 a los otorgados).'];
            }
            $caducidad = blank($f['fecha_caducidad']) ? null : self::fecha($f['fecha_caducidad']);
            if (! blank($f['fecha_caducidad']) && $caducidad === null) {
                $errores[] = ['fila' => $n, 'campo' => 'fecha_caducidad', 'mensaje' => 'Fecha no válida. Use dd/mm/aaaa.'];
            }

            if (count($errores) > $antes) {
                continue;
            }

            $inicio = $empleado->fecha_alta->toImmutable()->addYears($aniversario)->toDateString();
            if ($inicio > $hoy) {
                $errores[] = ['fila' => $n, 'campo' => 'aniversario', 'mensaje' => "El aniversario {$aniversario} todavía no se cumple ({$inicio})."];

                continue;
            }
            if (isset($vistos["{$empleado->id}|{$aniversario}"])) {
                $errores[] = ['fila' => $n, 'campo' => 'aniversario', 'mensaje' => "Aniversario {$aniversario} repetido para {$numero} (fila {$vistos["{$empleado->id}|{$aniversario}"]})."];

                continue;
            }
            $vistos["{$empleado->id}|{$aniversario}"] = $n;
            $validos[] = compact('empleado', 'aniversario', 'inicio', 'otorgados', 'tomados', 'caducidad');
        }

        $resultado = ['validas' => count($validos), 'errores' => $errores];
        if ($errores !== [] || $soloValidar) {
            return $resultado;
        }

        $resultado['cargados'] = DB::transaction(function () use ($validos) {
            foreach ($validos as $v) {
                PeriodoVacaciones::updateOrCreate(
                    ['empleado_id' => $v['empleado']->id, 'aniversario' => $v['aniversario']],
                    [
                        'empresa_id' => $v['empleado']->empresa_id,
                        'fecha_inicial' => $v['inicio'],
                        'dia_otorgado' => $v['otorgados'],
                        'dia_tomado_previo' => $v['tomados'],
                        'fecha_caducidad' => $v['caducidad']?->toDateString(),
                        'origen' => PeriodoVacaciones::CARGA,
                    ],
                );
            }

            return count($validos);
        });

        return $resultado;
    }

    /** Fechas de Excel (número de serie), dd/mm/aaaa o aaaa-mm-dd. */
    private static function fecha(mixed $valor): ?CarbonImmutable
    {
        if (is_numeric($valor)) {
            try {
                return CarbonImmutable::instance(FechaExcel::excelToDateTimeObject((float) $valor));
            } catch (Throwable) {
                return null;
            }
        }
        foreach (['d/m/Y', 'Y-m-d'] as $formato) {
            try {
                $fecha = CarbonImmutable::createFromFormat("!{$formato}", (string) $valor);
            } catch (Throwable) {
                continue;
            }
            if ($fecha !== false && $fecha->format($formato) === (string) $valor) {
                return $fecha;
            }
        }

        return null;
    }
}
