<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Models\PeriodoVacaciones;
use App\Models\PermisoLaboral;
use App\Models\PoliticaVacaciones;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Vacaciones y Microsip (plan, sección 14.6, opción A: RH envía en lote desde su PC con el agente).
 *
 * - Documentos: lo autorizado queda "por registrar"; la orden `vacaciones` lo registra en Microsip (VACACIONES y
 *   USOS_PERIODOS_VAC, marca KRON_VAC) y quita lo cancelado que Microsip no ha pagado. Cada solicitud con su
 *   resultado; el VACACIONES_ID se guarda para que la prenómina no cree otro documento.
 * - Carga inicial: la orden `saldos_vacaciones` lee PERIODOS_VAC con lo usado; Kron muestra la revisión y, al
 *   aplicar, guarda cada aniversario (origen carga) y deja la fecha de corte en hoy.
 */
class ServicioVacacionesMicrosip
{
    /** Lo leído de Microsip sirve para aplicar durante este tiempo. */
    public const HORAS_VIGENCIA = 24;

    public function __construct(private readonly ServicioVacaciones $vacaciones) {}

    /** Solicitudes por registrar, por quitar o con error en Microsip. */
    public function pendientes(Empresa $empresa): Collection
    {
        return $empresa->permisosLaborales()
            ->whereIn('estatus_microsip', [PermisoLaboral::MICROSIP_POR_REGISTRAR, PermisoLaboral::MICROSIP_ERROR, PermisoLaboral::MICROSIP_POR_CANCELAR])
            ->whereHas('tipo', fn ($q) => $q->where('clave', 'VAC'))
            ->with('empresa', 'tipo', 'empleado.asignacionVigente.departamento')
            ->orderBy('fecha_inicio')
            ->get();
    }

    /**
     * Orden `vacaciones` con todo lo pendiente (o sólo los ids indicados).
     *
     * @param  list<int>|null  $ids
     * @return array{0: OrdenMicrosip, 1: string, 2: int}
     */
    public function crearOrden(Empresa $empresa, ?array $ids, Usuario $usuario): array
    {
        $pendientes = $this->pendientes($empresa)->when($ids !== null, fn ($c) => $c->whereIn('id', $ids));

        $registrar = $pendientes
            ->filter(fn (PermisoLaboral $p) => $p->estatus === PermisoLaboral::AUTORIZADO && $p->clave_externa === null && $p->empleado->clave_externa)
            ->map(fn (PermisoLaboral $p) => [
                'permiso_id' => $p->id,
                'empleado_id' => (int) $p->empleado->clave_externa,
                'fecha_inicial' => $p->fecha_inicio->toDateString(),
                'fecha_final' => $p->fecha_fin->toDateString(),
                'dias' => (float) $p->dia,
            ])->values()->all();
        $cancelar = $pendientes
            ->filter(fn (PermisoLaboral $p) => $p->estatus_microsip === PermisoLaboral::MICROSIP_POR_CANCELAR && $p->clave_externa)
            ->map(fn (PermisoLaboral $p) => ['permiso_id' => $p->id, 'vacaciones_id' => (int) $p->clave_externa])
            ->values()->all();

        if ($registrar === [] && $cancelar === []) {
            throw new ErrorNegocio('SIN_VACACIONES_PENDIENTES', 'No hay vacaciones por registrar ni por quitar en Microsip.', 422);
        }

        [$orden, $codigo] = OrdenMicrosip::emitir($empresa, 'vacaciones', null, ['registrar' => $registrar, 'cancelar' => $cancelar], $usuario);

        return [$orden, $codigo, count($registrar) + count($cancelar)];
    }

    /** El agente reportó la orden `vacaciones`: se anota el resultado en cada solicitud. */
    public function aplicarResultado(OrdenMicrosip $orden): void
    {
        $enviados = collect([...($orden->contenido['registrar'] ?? []), ...($orden->contenido['cancelar'] ?? [])])->pluck('permiso_id')->all();
        $resultados = collect($orden->resultado['vacaciones'] ?? [])->filter(fn ($r) => is_array($r) && in_array($r['permiso_id'] ?? null, $enviados, true));

        DB::transaction(function () use ($orden, $resultados) {
            foreach ($resultados as $r) {
                $permiso = PermisoLaboral::where('empresa_id', $orden->empresa_id)->find($r['permiso_id']);
                if (! $permiso) {
                    continue;
                }
                $exito = (bool) ($r['exito'] ?? false);
                $mensaje = isset($r['mensaje']) ? mb_substr((string) $r['mensaje'], 0, 255) : null;

                if (($r['accion'] ?? null) === 'cancelar') {
                    $permiso->update($exito
                        ? ['estatus_microsip' => PermisoLaboral::MICROSIP_CANCELADO, 'clave_externa' => null, 'mensaje_microsip' => null]
                        : ['mensaje_microsip' => $mensaje]); // sigue por quitar
                } else {
                    $permiso->update($exito
                        ? ['estatus_microsip' => PermisoLaboral::MICROSIP_REGISTRADO, 'clave_externa' => (string) $r['vacaciones_id'], 'mensaje_microsip' => null]
                        : ['estatus_microsip' => PermisoLaboral::MICROSIP_ERROR, 'mensaje_microsip' => $mensaje]);
                }
            }
        });
    }

    // ── Carga inicial desde Microsip ───────────────────────────────────────

    public function crearOrdenSaldos(Empresa $empresa, Usuario $usuario): array
    {
        // Lo leído antes y no aplicado se descarta.
        $empresa->ordenesMicrosip()->where('tipo', 'saldos_vacaciones')->whereNull('fecha_aplicacion')->whereNotNull('resultado')->update(['resultado' => null]);

        return OrdenMicrosip::emitir($empresa, 'saldos_vacaciones', null, null, $usuario);
    }

    /**
     * Revisión: por empleado de Kron (ligado por clave de Microsip), cada aniversario con días y usados.
     *
     * @return array<string, mixed>
     */
    public function revisarSaldos(OrdenMicrosip $orden): array
    {
        $this->validarOrdenSaldos($orden);
        if ($orden->fecha_aplicacion) {
            return ['aplicada' => true, 'resumen' => $orden->resultado['resumen'] ?? null];
        }

        $plan = $this->planearSaldos($orden);

        return [
            'aplicada' => false,
            'vigente_hasta' => $orden->fecha_conclusion?->addHours(self::HORAS_VIGENCIA),
            'resumen' => $plan['resumen'],
            'empleados' => $plan['empleados'],
            'avisos' => $plan['avisos'],
        ];
    }

    /** Aplica la carga: guarda cada aniversario y deja la fecha de corte en hoy. */
    public function aplicarSaldos(OrdenMicrosip $orden, Usuario $usuario): array
    {
        $this->validarOrdenSaldos($orden);

        return DB::transaction(function () use ($orden, $usuario) {
            $orden = OrdenMicrosip::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            if ($orden->fecha_aplicacion) {
                throw new ErrorNegocio('IMPORTACION_APLICADA', 'Esta carga ya se aplicó.', 422);
            }
            if ($orden->fecha_conclusion?->addHours(self::HORAS_VIGENCIA)->isPast()) {
                throw new ErrorNegocio('IMPORTACION_VENCIDA', 'Lo leído de Microsip ya es muy antiguo. Vuelva a leer.', 422);
            }

            $plan = $this->planearSaldos($orden);
            foreach ($plan['empleados'] as $e) {
                foreach ($e['periodos'] as $p) {
                    if ($p['accion'] === 'igual') {
                        continue;
                    }
                    PeriodoVacaciones::updateOrCreate(
                        ['empleado_id' => $e['empleado_id'], 'aniversario' => $p['aniversario']],
                        [
                            'empresa_id' => $orden->empresa_id,
                            'fecha_inicial' => $p['fecha_inicial'],
                            'dia_otorgado' => $p['dias'],
                            'dia_tomado_previo' => $p['tomado_previo'],
                            'fecha_caducidad' => $p['fecha_caducidad'],
                            'origen' => PeriodoVacaciones::CARGA,
                            'clave_externa' => $p['clave'],
                        ],
                    );
                }
            }

            $hoy = CarbonImmutable::now($orden->empresa->zona_horaria)->toDateString();
            PoliticaVacaciones::where('empresa_id', $orden->empresa_id)->update(['fecha_corte' => $hoy]);

            $orden->update(['resultado' => ['resumen' => $plan['resumen']], 'fecha_aplicacion' => CarbonImmutable::now('UTC'), 'aplicado_por' => $usuario->id]);

            return $plan['resumen'];
        });
    }

    private function validarOrdenSaldos(OrdenMicrosip $orden): void
    {
        if ($orden->tipo !== 'saldos_vacaciones') {
            throw new ErrorNegocio('ORDEN_INVALIDA', 'La orden no es una carga de saldos de vacaciones.', 404);
        }
        if ($orden->estatus !== 'completada' || (! $orden->fecha_aplicacion && ! isset($orden->resultado['periodos']))) {
            throw new ErrorNegocio('IMPORTACION_NO_DISPONIBLE', $orden->estatus === 'fallida'
                ? 'El agente no pudo leer Microsip: '.($orden->mensaje ?? 'error desconocido').'.'
                : 'Lo leído de Microsip ya no está disponible. Vuelva a leer.', 422);
        }
    }

    /** @return array{empleados: list<array>, avisos: list<string>, resumen: array<string, int>} */
    private function planearSaldos(OrdenMicrosip $orden): array
    {
        $datos = Validator::make($orden->resultado ?? [], [
            'periodos' => ['present', 'array'],
            'periodos.*.id' => ['required', 'integer'],
            'periodos.*.empleado_id' => ['required', 'integer'],
            'periodos.*.fecha_inicial' => ['required', 'date_format:Y-m-d'],
            'periodos.*.dias' => ['required', 'numeric'],
            'periodos.*.usados' => ['required', 'numeric'],
            'periodos.*.fecha_caducidad' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($datos->fails()) {
            throw new ErrorNegocio('IMPORTACION_INVALIDA', 'Lo que envió el agente no tiene el formato esperado: '.$datos->errors()->first(), 422);
        }

        $periodos = collect($datos->validated()['periodos'])->groupBy('empleado_id');
        $empleados = Empleado::where('empresa_id', $orden->empresa_id)->enAlta()
            ->whereIn('clave_externa', $periodos->keys()->map(fn ($k) => (string) $k))
            ->with('periodosVacaciones.usos.permiso')
            ->get()
            ->sortBy('numero_empleado', SORT_NATURAL);

        $avisos = [];
        $sinKron = $periodos->keys()->diff($empleados->pluck('clave_externa')->map(fn ($c) => (int) $c))->count();
        if ($sinKron > 0) {
            $avisos[] = "{$sinKron} empleados con vacaciones en Microsip no están ligados en Kron; impórtelos desde Microsip primero.";
        }

        $plan = [];
        $resumen = ['empleados' => 0, 'aniversarios' => 0, 'nuevos' => 0, 'actualizados' => 0, 'sin_cambios' => 0];
        foreach ($empleados as $empleado) {
            $alta = $empleado->fecha_alta->toImmutable();
            $existentes = $empleado->periodosVacaciones->keyBy('aniversario');

            // El periodo de Microsip empieza en el aniversario (a veces unos días después): se redondea.
            $porAniversario = $periodos[(int) $empleado->clave_externa]
                ->groupBy(fn ($p) => (int) round($alta->diffInDays(CarbonImmutable::parse($p['fecha_inicial'])) / 365.25));

            $renglones = [];
            foreach ($porAniversario as $aniversario => $grupo) {
                if ($aniversario < 1) {
                    $avisos[] = "{$empleado->numero_empleado}: un periodo de Microsip empieza antes de cumplir un año; no se carga.";

                    continue;
                }
                $dias = round((float) $grupo->sum('dias'), 2);
                $usados = round((float) $grupo->sum('usados'), 2);
                $existente = $existentes->get($aniversario);
                // Lo que Kron ya registró en Microsip está en los usados de Microsip y en los usos de Kron: no se cuenta dos veces.
                $yaEnKron = $existente ? round((float) $existente->usos->filter(fn ($u) => $u->permiso?->estatus_microsip === PermisoLaboral::MICROSIP_REGISTRADO)->sum('dia'), 2) : 0.0;
                $tomadoPrevio = max(0.0, round($usados - $yaEnKron, 2));
                $caducidad = $grupo->pluck('fecha_caducidad')->filter()->max();

                $accion = ! $existente ? 'nuevo'
                    : ((float) $existente->dia_otorgado === $dias && (float) $existente->dia_tomado_previo === $tomadoPrevio
                        && $existente->fecha_caducidad?->toDateString() === $caducidad ? 'igual' : 'actualiza');
                $resumen[match ($accion) {
                    'nuevo' => 'nuevos', 'actualiza' => 'actualizados', default => 'sin_cambios'
                }]++;
                $resumen['aniversarios']++;

                $renglones[] = [
                    'aniversario' => $aniversario,
                    'fecha_inicial' => $alta->addYears($aniversario)->toDateString(),
                    'dias' => $dias,
                    'usados' => $usados,
                    'tomado_previo' => $tomadoPrevio,
                    'restante' => round($dias - $usados, 2),
                    'fecha_caducidad' => $caducidad,
                    'clave' => (string) $grupo->first()['id'],
                    'accion' => $accion,
                    'kron' => $existente ? ['dias' => (float) $existente->dia_otorgado, 'tomado_previo' => (float) $existente->dia_tomado_previo] : null,
                ];
            }

            if ($renglones !== []) {
                $resumen['empleados']++;
                $plan[] = [
                    'empleado_id' => $empleado->id,
                    'numero' => $empleado->numero_empleado,
                    'nombre' => $empleado->nombreCompleto(),
                    'disponible_microsip' => round(collect($renglones)->sum('restante'), 2),
                    'periodos' => collect($renglones)->sortBy('aniversario')->values()->all(),
                ];
            }
        }

        return ['empleados' => $plan, 'avisos' => $avisos, 'resumen' => $resumen];
    }
}
