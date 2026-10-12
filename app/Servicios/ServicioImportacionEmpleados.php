<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Usuario;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use Throwable;

/**
 * Importación masiva de empleados desde Excel/CSV. Primero valida todo el archivo; si hay un solo error
 * no se inserta nada. Así RH corrige y vuelve a subir sin dejar cargas a medias.
 */
class ServicioImportacionEmpleados
{
    public const MAXIMO_FILAS = 5000;

    /** Columnas de la plantilla, en orden. */
    public const COLUMNAS = [
        'numero_empleado', 'nombre', 'apellido_paterno', 'apellido_materno', 'fecha_alta',
        'departamento', 'puesto', 'division', 'curp', 'rfc', 'nss', 'correo', 'telefono',
    ];

    /** Encabezados alternos que se aceptan (ya normalizados a slug). */
    private const ALIAS = [
        'numero_de_empleado' => 'numero_empleado',
        'no_empleado' => 'numero_empleado',
        'num_empleado' => 'numero_empleado',
        'numero' => 'numero_empleado',
        'nombres' => 'nombre',
        'paterno' => 'apellido_paterno',
        'materno' => 'apellido_materno',
        'fecha_de_alta' => 'fecha_alta',
        'fecha_ingreso' => 'fecha_alta',
        'fecha_de_ingreso' => 'fecha_alta',
        'area' => 'departamento',
        'telefono_celular' => 'telefono',
        'email' => 'correo',
    ];

    public function __construct(
        private readonly ServicioEmpleados $empleados,
        private readonly ServicioSuscripcion $suscripciones,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $filas  filas con encabezados (slug)
     * @return array{validas: int, errores: list<array{fila: int, campo: string, mensaje: string}>, catalogos_nuevos: array<string, list<string>>, importados?: int}
     */
    public function procesar(Empresa $empresa, array $filas, bool $crearCatalogos, bool $soloValidar, Usuario $registrador): array
    {
        $filas = $this->normalizar($filas);

        if ($filas->isEmpty()) {
            throw new ErrorNegocio('ARCHIVO_VACIO', 'El archivo no tiene filas con datos.', 422);
        }

        if ($filas->count() > self::MAXIMO_FILAS) {
            throw new ErrorNegocio('ARCHIVO_GRANDE', 'El archivo excede '.self::MAXIMO_FILAS.' filas. Divídalo en varios archivos.', 422);
        }

        $catalogos = $this->cargarCatalogos($empresa);
        [$errores, $catalogosNuevos] = $this->validar($empresa, $filas, $catalogos, $crearCatalogos);

        try {
            $this->suscripciones->validarLimiteEmpleados($empresa->cuenta, $filas->count());
        } catch (ErrorNegocio $e) {
            array_unshift($errores, ['fila' => 0, 'campo' => 'general', 'mensaje' => $e->getMessage()]);
        }

        $resultado = ['validas' => $filas->count() - collect($errores)->pluck('fila')->unique()->count(), 'errores' => $errores, 'catalogos_nuevos' => $catalogosNuevos];

        if ($errores !== [] || $soloValidar) {
            return $resultado;
        }

        $resultado['importados'] = DB::transaction(function () use ($empresa, $filas, $catalogos, $catalogosNuevos, $registrador) {
            $this->suscripciones->validarLimiteEmpleados($this->empleados->bloquearCuenta($empresa), $filas->count());

            $catalogos = $this->crearCatalogosFaltantes($empresa, $catalogos, $catalogosNuevos);

            foreach ($filas as $fila) {
                $this->empleados->crear($empresa, $this->datosEmpleado($fila), [
                    'division_id' => $catalogos['divisiones'][self::llave($fila['division'])] ?? null,
                    'departamento_id' => $catalogos['departamentos'][self::llave($fila['departamento'])] ?? null,
                    'puesto_id' => $catalogos['puestos'][self::llave($fila['puesto'])] ?? null,
                ], $registrador);
            }

            return $filas->count();
        });

        return $resultado;
    }

    /**
     * @return Collection<int, array<string, mixed>> indexada por número de fila de Excel (encabezado = 1)
     */
    private function normalizar(array $filas): Collection
    {
        return collect($filas)
            ->map(function (array $fila) {
                $normalizada = array_fill_keys(self::COLUMNAS, null);

                foreach ($fila as $encabezado => $valor) {
                    $clave = self::ALIAS[$encabezado] ?? $encabezado;
                    if (array_key_exists($clave, $normalizada)) {
                        $normalizada[$clave] = is_string($valor) ? trim($valor) : $valor;
                    }
                }

                return $normalizada;
            })
            ->mapWithKeys(fn ($fila, $indice) => [$indice + 2 => $fila])
            ->reject(fn ($fila) => collect($fila)->filter(fn ($v) => $v !== null && $v !== '')->isEmpty());
    }

    /**
     * @return array{0: list<array{fila: int, campo: string, mensaje: string}>, 1: array<string, list<string>>}
     */
    private function validar(Empresa $empresa, Collection $filas, array $catalogos, bool $crearCatalogos): array
    {
        $errores = [];
        $agregar = function (int $fila, string $campo, string $mensaje) use (&$errores) {
            $errores[] = ['fila' => $fila, 'campo' => $campo, 'mensaje' => $mensaje];
        };

        $numerosExistentes = Empleado::withTrashed()->where('empresa_id', $empresa->id)
            ->pluck('numero_empleado')->map(fn ($n) => Str::upper($n))->flip();
        $curpsExistentes = Empleado::withTrashed()->where('empresa_id', $empresa->id)->whereNotNull('curp')
            ->pluck('curp')->map(fn ($c) => Str::upper($c))->flip();

        $numerosEnArchivo = [];
        $curpsEnArchivo = [];
        $nuevos = ['divisiones' => [], 'departamentos' => [], 'puestos' => []];

        foreach ($filas as $numeroFila => $fila) {
            foreach (['numero_empleado', 'nombre', 'apellido_paterno', 'fecha_alta'] as $requerido) {
                if (blank($fila[$requerido])) {
                    $agregar($numeroFila, $requerido, 'Es obligatorio.');
                }
            }

            $numero = Str::upper((string) $fila['numero_empleado']);
            if ($numero !== '') {
                if (! preg_match('/^[A-Z0-9]{1,15}$/', $numero)) {
                    $agregar($numeroFila, 'numero_empleado', 'Sólo letras y números, máximo 15 caracteres.');
                } elseif ($numerosExistentes->has($numero)) {
                    $agregar($numeroFila, 'numero_empleado', "El número {$numero} ya existe en la empresa.");
                } elseif (isset($numerosEnArchivo[$numero])) {
                    $agregar($numeroFila, 'numero_empleado', "El número {$numero} está repetido (también en la fila {$numerosEnArchivo[$numero]}).");
                } else {
                    $numerosEnArchivo[$numero] = $numeroFila;
                }
            }

            if (! blank($fila['fecha_alta']) && self::fecha($fila['fecha_alta']) === null) {
                $agregar($numeroFila, 'fecha_alta', 'Fecha no válida. Use dd/mm/aaaa.');
            }

            $curp = Str::upper((string) $fila['curp']);
            if ($curp !== '') {
                if (! preg_match(Reglas::PATRON_CURP, $curp)) {
                    $agregar($numeroFila, 'curp', 'CURP con formato inválido.');
                } elseif ($curpsExistentes->has($curp) || isset($curpsEnArchivo[$curp])) {
                    $agregar($numeroFila, 'curp', "La CURP {$curp} ya está registrada.");
                } else {
                    $curpsEnArchivo[$curp] = true;
                }
            }

            if (! blank($fila['rfc']) && ! preg_match('/^[A-ZÑ&]{4}\d{6}[A-Z0-9]{3}$/iu', (string) $fila['rfc'])) {
                $agregar($numeroFila, 'rfc', 'RFC de persona física inválido (13 caracteres).');
            }

            if (! blank($fila['nss']) && ! preg_match('/^\d{11}$/', (string) $fila['nss'])) {
                $agregar($numeroFila, 'nss', 'El NSS debe tener 11 dígitos.');
            }

            if (! blank($fila['correo']) && ! filter_var($fila['correo'], FILTER_VALIDATE_EMAIL)) {
                $agregar($numeroFila, 'correo', 'Correo inválido.');
            }

            foreach (['division' => 'divisiones', 'departamento' => 'departamentos', 'puesto' => 'puestos'] as $campo => $catalogo) {
                $valor = (string) $fila[$campo];
                if ($valor === '' || isset($catalogos[$catalogo][self::llave($valor)])) {
                    continue;
                }

                if ($crearCatalogos) {
                    $nuevos[$catalogo][self::llave($valor)] = $valor;
                } else {
                    $agregar($numeroFila, $campo, "\"{$valor}\" no existe en la empresa.");
                }
            }
        }

        return [$errores, array_map(fn ($lista) => array_values($lista), $nuevos)];
    }

    /**
     * Catálogos de la empresa indexados por nombre y por clave (sin acentos ni mayúsculas).
     *
     * @return array{divisiones: array<string, int>, departamentos: array<string, int>, puestos: array<string, int>}
     */
    private function cargarCatalogos(Empresa $empresa): array
    {
        $indexar = function ($registros) {
            $indice = [];
            foreach ($registros as $registro) {
                $indice[self::llave($registro->nombre)] = $registro->id;
                if ($registro->clave) {
                    $indice[self::llave($registro->clave)] = $registro->id;
                }
            }

            return $indice;
        };

        return [
            'divisiones' => $indexar($empresa->divisiones()->get(['id', 'nombre', 'clave'])),
            'departamentos' => $indexar($empresa->departamentos()->get(['id', 'nombre', 'clave'])),
            'puestos' => $indexar($empresa->puestos()->get(['id', 'nombre', 'clave'])),
        ];
    }

    private function crearCatalogosFaltantes(Empresa $empresa, array $catalogos, array $nuevos): array
    {
        foreach ($nuevos as $catalogo => $nombres) {
            foreach ($nombres as $nombre) {
                $catalogos[$catalogo][self::llave($nombre)] = $empresa->{$catalogo}()->create(['nombre' => $nombre])->id;
            }
        }

        return $catalogos;
    }

    private function datosEmpleado(array $fila): array
    {
        $texto = fn ($valor) => blank($valor) ? null : (string) $valor;

        return [
            'numero_empleado' => Str::upper((string) $fila['numero_empleado']),
            'nombre' => (string) $fila['nombre'],
            'apellido_paterno' => (string) $fila['apellido_paterno'],
            'apellido_materno' => $texto($fila['apellido_materno']),
            'fecha_alta' => self::fecha($fila['fecha_alta'])->toDateString(),
            'curp' => $texto($fila['curp']) ? Str::upper($fila['curp']) : null,
            'rfc' => $texto($fila['rfc']) ? Str::upper($fila['rfc']) : null,
            'nss' => $texto($fila['nss']),
            'correo' => $texto($fila['correo']) ? Str::lower($fila['correo']) : null,
            'telefono' => $texto($fila['telefono']),
        ];
    }

    /** Acepta fechas de Excel (número de serie), dd/mm/aaaa, dd-mm-aaaa y aaaa-mm-dd. */
    private static function fecha(mixed $valor): ?CarbonImmutable
    {
        if (is_numeric($valor)) {
            try {
                return CarbonImmutable::instance(FechaExcel::excelToDateTimeObject((float) $valor));
            } catch (Throwable) {
                return null;
            }
        }

        // Carbon lanza excepción si el texto no coincide con el formato: se prueba cada uno por separado.
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d'] as $formato) {
            try {
                $fecha = CarbonImmutable::createFromFormat("!{$formato}", (string) $valor);
            } catch (Throwable) {
                continue;
            }

            // Descarta fechas desbordadas (31/02 → 03/03).
            if ($fecha !== false && $fecha->format($formato) === (string) $valor) {
                return $fecha;
            }
        }

        return null;
    }

    /** "Recursos Humanos" y "recursos humanos" son el mismo departamento. */
    private static function llave(?string $valor): string
    {
        return Str::lower(Str::ascii(trim((string) $valor)));
    }
}
