<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use App\Models\OrdenMicrosip;
use App\Models\Puesto;
use App\Models\Usuario;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Importación de empleados, departamentos y puestos desde Microsip Nómina (plan, sección 13.2).
 *
 * El agente lee Microsip con el usuario de quien importa y sube lo leído como resultado de una orden "importar".
 * Aquí se compara contra Kron (revisión previa) y, si RH la confirma, se aplica todo o nada:
 * - Cada registro de Kron guarda su clave de Microsip (clave_externa) para actualizar en vez de duplicar.
 *   La primera vez, los empleados que ya existían se ligan por número de empleado y los catálogos por nombre.
 * - Activos en Microsip que no están en Kron → altas. Cambios de nombre, RFC, CURP, NSS, departamento o puesto → se actualizan.
 * - De baja en Microsip y activo en Kron → baja con la fecha y causa de su liquidación en Microsip. Sin liquidación,
 *   con checadas en Kron después de esa fecha o con fecha anterior a su alta en Kron queda "por revisar".
 * - Reingresos (activo en Microsip, de baja en Kron) no se aplican solos: quedan "por revisar".
 * - RFC, CURP o NSS con formato inválido (o CURP ya usada por otro empleado) no detienen la importación: se omite ese dato y se avisa.
 */
class ServicioImportacionMicrosip
{
    /** Lo leído de Microsip deja de servir para aplicar después de este tiempo: hay que volver a leer. */
    public const HORAS_VIGENCIA = 24;

    private const ESTATUS_ACTIVO = 'A';

    private const CAMPOS = ['nombre', 'apellido_paterno', 'apellido_materno', 'rfc', 'curp', 'nss'];

    /** Causas de baja del IMSS que usa Microsip (EXCEP_EMPLEADOS.CAUSA_BAJA en la liquidación). */
    private const CAUSAS_BAJA = [
        '1' => 'Término de contrato', '2' => 'Separación voluntaria', '3' => 'Abandono de empleo', '4' => 'Defunción',
        '5' => 'Clausura', '6' => 'Otra causa', '7' => 'Ausentismo', '8' => 'Rescisión de contrato', '9' => 'Jubilación',
        'A' => 'Pensión',
    ];

    public function __construct(
        private readonly ServicioEmpleados $empleados,
        private readonly ServicioSuscripcion $suscripciones,
    ) {}

    /**
     * Revisión previa: qué haría la importación sin cambiar nada.
     *
     * @return array<string, mixed>
     */
    public function revisar(OrdenMicrosip $orden): array
    {
        $this->validarOrden($orden);

        if ($orden->fecha_aplicacion) {
            return ['aplicada' => true, 'fecha_aplicacion' => $orden->fecha_aplicacion, 'resumen' => $orden->resultado['resumen'] ?? null];
        }

        $plan = $this->planear($orden->empresa, $this->leerMicrosip($orden));

        return [
            'aplicada' => false,
            'vigente_hasta' => $this->vigenteHasta($orden),
            'resumen' => $plan['resumen'],
            'nuevos' => array_map(fn ($n) => Arr::except($n, ['datos', 'asignacion']), $plan['nuevos']),
            'cambios' => array_map(fn ($c) => Arr::except($c, ['actualizar', 'asignacion', 'empleado']), $plan['cambios']),
            'bajas' => array_map(fn ($b) => Arr::except($b, ['empleado', 'ligar']), $plan['bajas']),
            'por_revisar' => $plan['por_revisar'],
            'sin_microsip' => $plan['sin_microsip'],
            'catalogos_nuevos' => [
                'departamentos' => array_values(array_map(fn ($c) => $c['nombre'], array_filter($plan['catalogos']['departamentos'], fn ($c) => $c['id'] === null))),
                'puestos' => array_values(array_map(fn ($c) => $c['nombre'], array_filter($plan['catalogos']['puestos'], fn ($c) => $c['id'] === null))),
            ],
            'avisos' => $plan['avisos'],
            'errores' => $plan['errores'],
        ];
    }

    /**
     * Aplica la importación (todo o nada). Vuelve a planear contra el estado actual de Kron.
     *
     * @return array<string, int>
     */
    public function aplicar(OrdenMicrosip $orden, Usuario $usuario): array
    {
        $this->validarOrden($orden);

        return DB::transaction(function () use ($orden, $usuario) {
            $orden = OrdenMicrosip::whereKey($orden->id)->lockForUpdate()->firstOrFail();

            if ($orden->fecha_aplicacion) {
                throw new ErrorNegocio('IMPORTACION_APLICADA', 'Esta importación ya se aplicó.', 422);
            }
            if ($this->vigenteHasta($orden)->isPast()) {
                throw new ErrorNegocio('IMPORTACION_VENCIDA', 'Lo leído de Microsip ya es muy antiguo. Vuelva a importar.', 422);
            }

            $empresa = $orden->empresa;
            $plan = $this->planear($empresa, $this->leerMicrosip($orden));

            if ($plan['errores'] !== []) {
                throw new ErrorNegocio('IMPORTACION_CON_ERRORES', 'La importación tiene errores; corríjalos en Microsip o en Kron y vuelva a importar.', 422, [
                    'errores' => $plan['errores'],
                ]);
            }

            if ($plan['nuevos'] !== []) {
                $this->suscripciones->validarLimiteEmpleados($this->empleados->bloquearCuenta($empresa), count($plan['nuevos']));
            }

            $catalogos = $this->guardarCatalogos($empresa, $plan['catalogos']);
            $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();

            foreach ($plan['nuevos'] as $nuevo) {
                $this->empleados->crear($empresa, $nuevo['datos'], $this->resolverAsignacion($nuevo['asignacion'], $catalogos), $usuario);
            }

            foreach ($plan['cambios'] as $cambio) {
                /** @var Empleado $empleado */
                $empleado = $cambio['empleado'];
                if ($cambio['actualizar'] !== []) {
                    $empleado->update($cambio['actualizar']);
                }
                if ($cambio['asignacion'] !== null) {
                    $this->cambiarAsignacion($empleado, $this->resolverAsignacion($cambio['asignacion'], $catalogos), $hoy, $usuario);
                }
            }

            foreach ($plan['bajas'] as $baja) {
                /** @var Empleado $empleado */
                $empleado = $baja['empleado'];
                if ($baja['ligar']) {
                    $empleado->update(['clave_externa' => $baja['clave']]);
                }
                $this->empleados->baja($empleado, $baja['fecha_baja'], $baja['motivo'], $usuario);
            }

            $resumen = $plan['resumen'];
            // Lo leído trae datos personales: ya aplicado sólo se conserva el resumen.
            $orden->update([
                'resultado' => ['resumen' => $resumen],
                'fecha_aplicacion' => CarbonImmutable::now('UTC'),
                'aplicado_por' => $usuario->id,
            ]);

            return $resumen;
        });
    }

    /** Al pedir otra importación se descarta lo leído en las anteriores sin aplicar (trae datos personales). */
    public function descartarPendientes(Empresa $empresa): void
    {
        $empresa->ordenesMicrosip()->where('tipo', 'importar')->whereNull('fecha_aplicacion')->whereNotNull('resultado')
            ->update(['resultado' => null]);
    }

    private function validarOrden(OrdenMicrosip $orden): void
    {
        if ($orden->tipo !== 'importar') {
            throw new ErrorNegocio('ORDEN_INVALIDA', 'La orden no es una importación.', 404);
        }
        if ($orden->estatus !== 'completada' || (! $orden->fecha_aplicacion && empty($orden->resultado['empleados']))) {
            throw new ErrorNegocio('IMPORTACION_NO_DISPONIBLE', match ($orden->estatus) {
                'fallida' => 'El agente no pudo leer Microsip: '.($orden->mensaje ?? 'error desconocido').'.',
                'completada' => 'Lo leído de esta importación ya no está disponible. Vuelva a importar.',
                default => 'El agente todavía no termina de leer Microsip.',
            }, 422);
        }
    }

    private function vigenteHasta(OrdenMicrosip $orden): CarbonImmutable
    {
        return ($orden->fecha_conclusion ?? CarbonImmutable::now('UTC'))->addHours(self::HORAS_VIGENCIA);
    }

    /**
     * Lo que subió el agente, validado (no se confía en su forma).
     *
     * @return array{departamentos: array<string, string>, puestos: array<string, string>, empleados: list<array<string, mixed>>}
     */
    private function leerMicrosip(OrdenMicrosip $orden): array
    {
        $datos = Validator::make($orden->resultado ?? [], [
            'departamentos' => ['present', 'array'],
            'departamentos.*.id' => ['required', 'integer'],
            'departamentos.*.nombre' => ['required', 'string', 'max:100'],
            'puestos' => ['present', 'array'],
            'puestos.*.id' => ['required', 'integer'],
            'puestos.*.nombre' => ['required', 'string', 'max:100'],
            'empleados' => ['required', 'array', 'max:'.ServicioImportacionEmpleados::MAXIMO_FILAS],
            'empleados.*.id' => ['required', 'integer', 'distinct'],
            'empleados.*.numero' => ['required', 'integer', 'min:0'],
            'empleados.*.nombres' => ['nullable', 'string', 'max:100'],
            'empleados.*.apellido_paterno' => ['nullable', 'string', 'max:100'],
            'empleados.*.apellido_materno' => ['nullable', 'string', 'max:100'],
            'empleados.*.rfc' => ['nullable', 'string', 'max:20'],
            'empleados.*.curp' => ['nullable', 'string', 'max:20'],
            'empleados.*.nss' => ['nullable', 'string', 'max:20'],
            'empleados.*.fecha_ingreso' => ['required', 'date_format:Y-m-d'],
            'empleados.*.estatus' => ['required', 'string', 'size:1'],
            'empleados.*.departamento_id' => ['nullable', 'integer'],
            'empleados.*.puesto_id' => ['nullable', 'integer'],
            'empleados.*.fecha_baja' => ['nullable', 'date_format:Y-m-d'],
            'empleados.*.causa_baja' => ['nullable', 'string', 'max:5'],
        ]);

        if ($datos->fails()) {
            throw new ErrorNegocio('IMPORTACION_INVALIDA', 'Lo que envió el agente no tiene el formato esperado: '.$datos->errors()->first(), 422);
        }

        $valido = $datos->validated();

        return [
            'departamentos' => collect($valido['departamentos'])->mapWithKeys(fn ($d) => [(string) $d['id'] => trim($d['nombre'])])->all(),
            'puestos' => collect($valido['puestos'])->mapWithKeys(fn ($p) => [(string) $p['id'] => trim($p['nombre'])])->all(),
            'empleados' => $valido['empleados'],
        ];
    }

    /**
     * Compara Microsip contra Kron. Devuelve lo que se aplicaría, con lo necesario para aplicarlo.
     *
     * @return array<string, mixed>
     */
    private function planear(Empresa $empresa, array $microsip): array
    {
        $kron = Empleado::withTrashed()->where('empresa_id', $empresa->id)
            ->with(['asignacionVigente.departamento:id,clave_externa,nombre', 'asignacionVigente.puesto:id,clave_externa,nombre'])
            ->get();
        $porClave = $kron->reject(fn (Empleado $e) => $e->trashed() || $e->clave_externa === null)->keyBy('clave_externa');
        $porNumero = $kron->keyBy(fn (Empleado $e) => Str::upper($e->numero_empleado));
        $curps = $kron->whereNotNull('curp')->mapWithKeys(fn (Empleado $e) => [Str::upper($e->curp) => $e->id]);

        $catalogos = [
            'departamentos' => $this->planearCatalogo($empresa->departamentos()->get(['id', 'nombre', 'clave_externa']), $microsip['departamentos']),
            'puestos' => $this->planearCatalogo($empresa->puestos()->get(['id', 'nombre', 'clave_externa']), $microsip['puestos']),
        ];
        $usados = ['departamentos' => [], 'puestos' => []];

        $plan = ['nuevos' => [], 'cambios' => [], 'bajas' => [], 'por_revisar' => [], 'sin_microsip' => [], 'avisos' => [], 'errores' => []];
        $ligados = [];
        $curpsEnImportacion = [];
        $sinCambios = 0;

        foreach ($microsip['empleados'] as $m) {
            $clave = (string) $m['id'];
            $numero = (string) $m['numero'];
            $activo = $m['estatus'] === self::ESTATUS_ACTIVO;
            $nombre = trim(implode(' ', array_filter([$m['nombres'] ?? null, $m['apellido_paterno'] ?? null, $m['apellido_materno'] ?? null])));
            $ref = ['clave' => $clave, 'numero' => $numero, 'nombre' => $nombre];
            $avisar = function (string $campo, string $mensaje) use (&$plan, $ref) {
                $plan['avisos'][] = [...$ref, 'campo' => $campo, 'mensaje' => $mensaje];
            };

            // Empleado de Kron: por su clave de Microsip o, la primera vez, por número de empleado.
            $empleado = $porClave->get($clave);
            $ligarPorNumero = false;
            if (! $empleado && ($candidato = $porNumero->get(Str::upper($numero)))) {
                if ($candidato->trashed()) {
                    if ($activo) {
                        $plan['errores'][] = [...$ref, 'campo' => 'numero', 'mensaje' => "El número {$numero} pertenece a un empleado eliminado de Kron; cambie el número en Microsip o restaure al empleado."];
                    }

                    continue;
                }
                if ($candidato->clave_externa !== null) {
                    $plan['errores'][] = [...$ref, 'campo' => 'numero', 'mensaje' => "El número {$numero} ya está ligado a otro empleado de Microsip ({$candidato->nombreCompleto()})."];

                    continue;
                }
                $empleado = $candidato;
                $ligarPorNumero = true;
            }

            if ($empleado) {
                $ligados[$empleado->id] = true;
            }

            if (! $activo) {
                if ($empleado?->estaEnAlta()) {
                    $this->planearBaja($plan, $ref, $empleado, $m, $ligarPorNumero);
                }

                continue;
            }

            if ($empleado && ! $empleado->estaEnAlta()) {
                $plan['por_revisar'][] = [...$ref, 'empleado_id' => $empleado->id, 'motivo' => 'Activo en Microsip y de baja en Kron: registre su reingreso en Kron si corresponde.'];

                continue;
            }

            if (blank($m['nombres'] ?? null) || blank($m['apellido_paterno'] ?? null)) {
                $plan['errores'][] = [...$ref, 'campo' => 'nombre', 'mensaje' => 'En Microsip le falta el nombre o el apellido paterno.'];

                continue;
            }

            $datos = $this->datosPersonales($m, $avisar);

            // La CURP es única en la empresa: si ya la tiene otro empleado se omite.
            if ($datos['curp'] !== null) {
                $duenio = $curps->get($datos['curp']);
                if (($duenio !== null && $duenio !== $empleado?->id) || isset($curpsEnImportacion[$datos['curp']])) {
                    $avisar('curp', "La CURP {$datos['curp']} ya la tiene otro empleado; no se importa.");
                    $datos['curp'] = null;
                } else {
                    $curpsEnImportacion[$datos['curp']] = true;
                }
            }

            $departamento = isset($m['departamento_id']) ? (string) $m['departamento_id'] : null;
            $puesto = isset($m['puesto_id']) ? (string) $m['puesto_id'] : null;
            $departamento = $departamento !== null && isset($catalogos['departamentos'][$departamento]) ? $departamento : null;
            $puesto = $puesto !== null && isset($catalogos['puestos'][$puesto]) ? $puesto : null;
            if ($departamento) {
                $usados['departamentos'][$departamento] = true;
            }
            if ($puesto) {
                $usados['puestos'][$puesto] = true;
            }

            if (! $empleado) {
                $plan['nuevos'][] = [
                    ...$ref,
                    'fecha_alta' => $m['fecha_ingreso'],
                    'departamento' => $departamento ? $catalogos['departamentos'][$departamento]['nombre'] : null,
                    'puesto' => $puesto ? $catalogos['puestos'][$puesto]['nombre'] : null,
                    'datos' => [
                        ...array_filter($datos, fn ($v) => $v !== null),
                        'clave_externa' => $clave,
                        'numero_empleado' => Str::upper($numero),
                        'fecha_alta' => $m['fecha_ingreso'],
                    ],
                    'asignacion' => ['departamentos' => $departamento, 'puestos' => $puesto],
                ];

                continue;
            }

            // Existente: sólo lo que cambió (sin distinguir mayúsculas ni acentos en los nombres).
            $campos = [];
            $actualizar = $ligarPorNumero ? ['clave_externa' => $clave] : [];
            foreach (self::CAMPOS as $campo) {
                $nuevo = $datos[$campo];
                $actual = $empleado->{$campo};
                $igual = in_array($campo, ['nombre', 'apellido_paterno', 'apellido_materno'], true)
                    ? self::llave($nuevo) === self::llave($actual)
                    : Str::upper((string) $nuevo) === Str::upper((string) $actual);
                // Un dato vacío o inválido en Microsip no borra el de Kron.
                if (! $igual && $nuevo !== null) {
                    $campos[] = ['campo' => $campo, 'actual' => $actual, 'nuevo' => $nuevo];
                    $actualizar[$campo] = $nuevo;
                }
            }

            $vigente = $empleado->asignacionVigente;
            $asignacion = null;
            $cambiaDepartamento = $departamento !== null && ! $this->esElMismo($vigente?->departamento, $catalogos['departamentos'][$departamento]);
            $cambiaPuesto = $puesto !== null && ! $this->esElMismo($vigente?->puesto, $catalogos['puestos'][$puesto]);
            if ($cambiaDepartamento || $cambiaPuesto) {
                $asignacion = [
                    'departamentos' => $departamento ?? $vigente?->departamento_id,
                    'puestos' => $puesto ?? $vigente?->puesto_id,
                    'conservar' => $vigente?->only(['division_id', 'jefe_empleado_id']) ?? [],
                    'departamento_kron' => $cambiaDepartamento ? null : $vigente?->departamento_id,
                    'puesto_kron' => $cambiaPuesto ? null : $vigente?->puesto_id,
                ];
                if ($cambiaDepartamento) {
                    $campos[] = ['campo' => 'departamento', 'actual' => $vigente?->departamento?->nombre, 'nuevo' => $catalogos['departamentos'][$departamento]['nombre']];
                }
                if ($cambiaPuesto) {
                    $campos[] = ['campo' => 'puesto', 'actual' => $vigente?->puesto?->nombre, 'nuevo' => $catalogos['puestos'][$puesto]['nombre']];
                }
            }

            if ($actualizar === [] && $asignacion === null) {
                $sinCambios++;

                continue;
            }

            $plan['cambios'][] = [
                ...$ref,
                'empleado_id' => $empleado->id,
                'ligado_por_numero' => $ligarPorNumero,
                'campos' => $campos,
                'empleado' => $empleado,
                'actualizar' => $actualizar,
                'asignacion' => $asignacion,
            ];
        }

        // Activos en Kron sin empleado en Microsip: no se podrán exportar a la prenómina.
        foreach ($kron as $e) {
            if (! $e->trashed() && $e->estaEnAlta() && ! isset($ligados[$e->id])) {
                $plan['sin_microsip'][] = ['empleado_id' => $e->id, 'numero' => $e->numero_empleado, 'nombre' => $e->nombreCompleto()];
            }
        }

        // Sólo se crean o ligan los catálogos que usa algún empleado activo.
        foreach ($catalogos as $tipo => $lista) {
            $catalogos[$tipo] = array_intersect_key($lista, $usados[$tipo]);
        }

        $plan['catalogos'] = $catalogos;
        $plan['resumen'] = [
            'empleados_microsip' => count($microsip['empleados']),
            'nuevos' => count($plan['nuevos']),
            'actualizados' => count($plan['cambios']),
            'sin_cambios' => $sinCambios,
            'bajas' => count($plan['bajas']),
            'por_revisar' => count($plan['por_revisar']),
            'sin_microsip' => count($plan['sin_microsip']),
            'departamentos_nuevos' => count(array_filter($catalogos['departamentos'], fn ($c) => $c['id'] === null)),
            'puestos_nuevos' => count(array_filter($catalogos['puestos'], fn ($c) => $c['id'] === null)),
            'avisos' => count($plan['avisos']),
            'errores' => count($plan['errores']),
        ];

        return $plan;
    }

    /**
     * De baja en Microsip y activo en Kron: se da de baja con la fecha de su liquidación. Sin ella (o si no cuadra
     * con lo que hay en Kron) queda por revisar con la razón.
     */
    private function planearBaja(array &$plan, array $ref, Empleado $empleado, array $m, bool $ligar): void
    {
        $fecha = $m['fecha_baja'] ?? null;
        $porRevisar = function (string $motivo) use (&$plan, $ref, $empleado) {
            $plan['por_revisar'][] = [...$ref, 'empleado_id' => $empleado->id, 'motivo' => $motivo];
        };

        if ($fecha === null) {
            $porRevisar('De baja en Microsip sin nómina de liquidación (no se sabe la fecha): dé de baja al empleado en Kron.');

            return;
        }

        $dia = CarbonImmutable::parse($fecha)->format('d/m/Y');
        if ($fecha < $empleado->fecha_alta->toDateString()) {
            $porRevisar("De baja en Microsip el {$dia}, antes de su alta en Kron (".$empleado->fecha_alta->format('d/m/Y').'): revise si es un reingreso.');

            return;
        }

        $ultimaChecada = Jornada::vigentes()->where('empleado_id', $empleado->id)->where('fecha', '>', $fecha)
            ->where('minuto_trabajado', '>', 0)->max('fecha');
        if ($ultimaChecada !== null) {
            $porRevisar("De baja en Microsip el {$dia}, pero en Kron trabajó después (".CarbonImmutable::parse($ultimaChecada)->format('d/m/Y').').');

            return;
        }

        $causa = self::CAUSAS_BAJA[strtoupper((string) ($m['causa_baja'] ?? ''))] ?? null;
        $plan['bajas'][] = [
            ...$ref,
            'empleado_id' => $empleado->id,
            'fecha_baja' => $fecha,
            'causa' => $causa,
            'motivo' => 'Baja en Microsip'.($causa ? " ({$causa})" : '').'.',
            'empleado' => $empleado,
            'ligar' => $ligar,
        ];
    }

    /**
     * Cada registro de Microsip con su equivalente en Kron: por clave de Microsip y, si no, por nombre.
     *
     * @param  Collection<int, Departamento|Puesto>  $kron
     * @param  array<string, string>  $microsip  clave → nombre
     * @return array<string, array{id: ?int, nombre: string, ligar: bool}>
     */
    private function planearCatalogo(Collection $kron, array $microsip): array
    {
        $porClave = $kron->whereNotNull('clave_externa')->keyBy('clave_externa');
        $porNombre = $kron->keyBy(fn ($c) => self::llave($c->nombre));
        $plan = [];

        foreach ($microsip as $clave => $nombre) {
            $existente = $porClave->get((string) $clave) ?? $porNombre->get(self::llave($nombre));
            $plan[(string) $clave] = [
                'id' => $existente?->id,
                'nombre' => $existente?->nombre ?? Str::limit($nombre, 100, ''),
                // Se liga por nombre sólo si ese catálogo de Kron todavía no tiene clave de Microsip.
                'ligar' => $existente !== null && $existente->clave_externa === null,
            ];
        }

        return $plan;
    }

    /**
     * Crea los catálogos nuevos y liga los existentes. Devuelve clave de Microsip → id de Kron.
     *
     * @return array{departamentos: array<string, int>, puestos: array<string, int>}
     */
    private function guardarCatalogos(Empresa $empresa, array $catalogos): array
    {
        $ids = ['departamentos' => [], 'puestos' => []];
        foreach (['departamentos' => Departamento::class, 'puestos' => Puesto::class] as $tipo => $modelo) {
            foreach ($catalogos[$tipo] as $clave => $c) {
                if ($c['id'] === null) {
                    $ids[$tipo][$clave] = $empresa->{$tipo}()->create(['nombre' => $c['nombre'], 'clave_externa' => $clave])->id;
                } else {
                    if ($c['ligar']) {
                        $modelo::whereKey($c['id'])->whereNull('clave_externa')->first()?->update(['clave_externa' => $clave]);
                    }
                    $ids[$tipo][$clave] = $c['id'];
                }
            }
        }

        return $ids;
    }

    /** Claves de Microsip → ids de Kron; lo que no cambió conserva el id de Kron. */
    private function resolverAsignacion(array $asignacion, array $catalogos): array
    {
        return [
            ...($asignacion['conservar'] ?? []),
            'departamento_id' => ($asignacion['departamento_kron'] ?? null)
                ?? (isset($asignacion['departamentos']) ? ($catalogos['departamentos'][$asignacion['departamentos']] ?? null) : null),
            'puesto_id' => ($asignacion['puesto_kron'] ?? null)
                ?? (isset($asignacion['puestos']) ? ($catalogos['puestos'][$asignacion['puestos']] ?? null) : null),
        ];
    }

    /** Nueva asignación desde hoy; si la vigente empezó hoy (o después) se corrige en su lugar. */
    private function cambiarAsignacion(Empleado $empleado, array $asignacion, string $hoy, Usuario $usuario): void
    {
        $vigente = $empleado->asignacionVigente;
        if ($vigente && $vigente->fecha_inicio->toDateString() >= $hoy) {
            $division = Departamento::whereKey($asignacion['departamento_id'])->value('division_id');
            $vigente->update([...$asignacion, 'division_id' => $division ?? ($asignacion['division_id'] ?? null)]);

            return;
        }

        $this->empleados->cambiarAsignacion($empleado, $asignacion, $hoy, 'Importación de Microsip', $usuario);
    }

    private function esElMismo(Departamento|Puesto|null $actual, array $microsip): bool
    {
        return $actual !== null && $microsip['id'] !== null && $actual->id === $microsip['id'];
    }

    /**
     * Datos personales de Microsip normalizados; lo inválido se omite con aviso.
     *
     * @return array{nombre: string, apellido_paterno: string, apellido_materno: ?string, rfc: ?string, curp: ?string, nss: ?string}
     */
    private function datosPersonales(array $m, callable $avisar): array
    {
        $texto = fn ($v) => blank($v) ? null : trim((string) $v);

        $rfc = $texto($m['rfc'] ?? null) ? Str::upper(str_replace(['-', ' '], '', $m['rfc'])) : null;
        if ($rfc !== null && ! preg_match('/^[A-ZÑ&]{4}\d{6}[A-Z0-9]{3}$/u', $rfc)) {
            $avisar('rfc', "RFC \"{$rfc}\" inválido en Microsip; no se importa.");
            $rfc = null;
        }

        $curp = $texto($m['curp'] ?? null) ? Str::upper($m['curp']) : null;
        if ($curp !== null && ! preg_match(Reglas::PATRON_CURP, $curp)) {
            $avisar('curp', "CURP \"{$curp}\" inválida en Microsip; no se importa.");
            $curp = null;
        }

        $nss = $texto($m['nss'] ?? null) ? preg_replace('/\D/', '', $m['nss']) : null;
        if ($nss !== null && ! preg_match('/^\d{11}$/', $nss)) {
            $avisar('nss', "NSS \"{$m['nss']}\" inválido en Microsip (deben ser 11 dígitos); no se importa.");
            $nss = null;
        }

        return [
            'nombre' => Str::limit((string) $texto($m['nombres']), 100, ''),
            'apellido_paterno' => Str::limit((string) $texto($m['apellido_paterno']), 100, ''),
            'apellido_materno' => $texto($m['apellido_materno'] ?? null),
            'rfc' => $rfc,
            'curp' => $curp,
            'nss' => $nss,
        ];
    }

    private static function llave(?string $valor): string
    {
        return Str::lower(Str::ascii(trim((string) $valor)));
    }
}
