<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\AjusteVacaciones;
use App\Models\AprobacionPermiso;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\PeriodoVacaciones;
use App\Models\PermisoLaboral;
use App\Models\PoliticaVacaciones;
use App\Models\TipoPermiso;
use App\Models\UsoPeriodoVacaciones;
use App\Models\Usuario;
use App\Notifications\NotificacionVacaciones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Vacaciones administradas por Kron (plan, sección 14).
 *
 * - Saldo por aniversario (periodos_vacaciones): los anteriores a la fecha de corte vienen de la carga inicial;
 *   desde ahí Kron crea cada aniversario con la tabla de la política. Disponible = otorgado + ajustes − tomado
 *   antes del corte − usado por solicitudes autorizadas − comprometido por solicitudes pendientes. Sin anticipo.
 * - Las solicitudes son permisos laborales de tipo VAC con días hábiles (según turno y festivos del empleado).
 * - Aprobación por pasos en orden (por omisión jefe directo → Recursos Humanos). El jefe directo es el de la
 *   asignación vigente o, si no tiene, el de su departamento; sin jefe con usuario el paso se omite. RH (vacaciones.autorizar, en su ámbito) puede
 *   aprobar en lugar del jefe. Nadie aprueba lo suyo ni dos pasos de la misma solicitud (salvo el administrador
 * de la cuenta). Al aprobar el último paso se consumen los días del aniversario más antiguo con saldo.
 * - Avisos por correo (en la cola, al confirmarse): a quien le toca aprobar y al empleado en cada avance.
 */
class ServicioVacaciones
{
    public function __construct(
        private readonly ServicioCalendarioTurno $calendario,
        private readonly ServicioPermisosLaborales $permisos,
    ) {}

    public function politica(Empresa $empresa): PoliticaVacaciones
    {
        return PoliticaVacaciones::where('empresa_id', $empresa->id)->first() ?? PoliticaVacaciones::porOmision($empresa);
    }

    public function activa(Empresa $empresa): bool
    {
        return $this->politica($empresa)->activo;
    }

    public function tipoVacaciones(Empresa $empresa): TipoPermiso
    {
        return $this->permisos->tipos($empresa)->firstWhere('clave', 'VAC')
            ?? throw new ErrorNegocio('SIN_TIPO_VACACIONES', 'La empresa no tiene el tipo de permiso de vacaciones (VAC).', 422);
    }

    public function esVacaciones(PermisoLaboral $permiso): bool
    {
        return $permiso->tipo?->clave === 'VAC';
    }

    /** Con el módulo activo, las vacaciones no pasan por el flujo genérico de permisos (sin saldo ni pasos). */
    public function asegurarFueraDelModulo(Empresa $empresa, int $tipoPermisoId): void
    {
        if ($this->activa($empresa) && $this->tipoVacaciones($empresa)->id === $tipoPermisoId) {
            throw new ErrorNegocio('USAR_MODULO_VACACIONES', 'Las vacaciones se piden y aprueban en el módulo de Vacaciones.', 422);
        }
    }

    /** Días laborales del empleado en el rango (sin descansos ni festivos). */
    public function diasHabiles(Empleado $empleado, string $inicio, string $fin): int
    {
        return count(array_filter($this->calendario->calendario($empleado, $inicio, $fin), fn ($d) => $d->esLaboral()));
    }

    /**
     * Crea los aniversarios cumplidos que falten, desde la fecha de corte (los anteriores vienen de la carga inicial).
     *
     * @return int periodos creados
     */
    public function generarPeriodos(Empleado $empleado, ?PoliticaVacaciones $politica = null, ?string $hasta = null): int
    {
        $politica ??= $this->politica($empleado->empresa);
        $hasta ??= CarbonImmutable::now($empleado->empresa->zona_horaria)->toDateString();
        $desde = $politica->fecha_corte?->toDateString() ?? $hasta;
        $existentes = $empleado->periodosVacaciones()->pluck('aniversario')->flip();

        $creados = 0;
        for ($n = 1; ($fecha = $empleado->fecha_alta->toImmutable()->addYears($n))->toDateString() <= $hasta; $n++) {
            if ($existentes->has($n) || $fecha->toDateString() < $desde) {
                continue;
            }
            $empleado->periodosVacaciones()->create([
                'empresa_id' => $empleado->empresa_id,
                'aniversario' => $n,
                'fecha_inicial' => $fecha->toDateString(),
                'dia_otorgado' => $politica->diasPorAntiguedad($n),
                'fecha_caducidad' => $politica->mes_caducidad ? $fecha->addMonths($politica->mes_caducidad)->toDateString() : null,
                'origen' => PeriodoVacaciones::KRON,
            ]);
            $creados++;
        }

        return $creados;
    }

    /**
     * Saldo por aniversario y totales.
     *
     * @return array{periodos: list<array<string, mixed>>, otorgado: float, tomado: float, comprometido: float, disponible: float}
     */
    public function saldo(Empleado $empleado): array
    {
        $hoy = CarbonImmutable::now($empleado->empresa->zona_horaria)->toDateString();
        $periodos = $empleado->periodosVacaciones()->withSum('ajustes', 'dia')
            ->withSum(['usos' => fn ($q) => $q->whereHas('permiso', fn ($p) => $p->where('estatus', PermisoLaboral::AUTORIZADO))], 'dia')
            ->get();

        $renglones = $periodos->map(function (PeriodoVacaciones $p) use ($hoy) {
            $ajustes = (float) $p->ajustes_sum_dia;
            $tomado = $p->dia_tomado_previo + (float) $p->usos_sum_dia;
            $restante = round($p->dia_otorgado + $ajustes - $tomado, 2);
            $caducado = $p->fecha_caducidad !== null && $p->fecha_caducidad->toDateString() < $hoy;

            return [
                'id' => $p->id,
                'aniversario' => $p->aniversario,
                'fecha_inicial' => $p->fecha_inicial->toDateString(),
                'fecha_caducidad' => $p->fecha_caducidad?->toDateString(),
                'otorgado' => $p->dia_otorgado,
                'ajustes' => $ajustes,
                'tomado' => round($tomado, 2),
                'restante' => $caducado ? 0.0 : max($restante, 0.0),
                'caducado' => $caducado,
                'origen' => $p->origen,
            ];
        });

        $comprometido = (float) $this->pendientes($empleado)->sum(fn (PermisoLaboral $p) => $this->diasDe($p, $empleado));
        $restante = (float) $renglones->sum('restante');

        return [
            'periodos' => $renglones->values()->all(),
            'otorgado' => (float) $renglones->sum(fn ($r) => $r['otorgado'] + $r['ajustes']),
            'tomado' => (float) $renglones->sum('tomado'),
            'comprometido' => $comprometido,
            'disponible' => round($restante - $comprometido, 2),
        ];
    }

    /**
     * Solicitud de vacaciones. La pide el empleado (o RH por él); con $autorizada RH la registra ya aprobada.
     */
    public function solicitar(Empleado $empleado, string $inicio, string $fin, ?string $motivo, Usuario $usuario, bool $porRh = false, bool $autorizada = false): PermisoLaboral
    {
        $empresa = $empleado->empresa;
        $politica = $this->politica($empresa);
        if (! $politica->activo) {
            throw new ErrorNegocio('VACACIONES_INACTIVAS', 'La empresa no tiene activado el control de vacaciones en Kron.', 422);
        }
        if ($fin < $inicio) {
            throw new ErrorNegocio('FECHAS_INVALIDAS', 'La fecha final no puede ser anterior a la inicial.', 422);
        }

        $hoy = CarbonImmutable::now($empresa->zona_horaria);
        if (! $porRh && $inicio < $hoy->addDays($politica->dia_anticipacion)->toDateString()) {
            throw new ErrorNegocio('SIN_ANTICIPACION', $politica->dia_anticipacion > 0
                ? "Las vacaciones se piden con al menos {$politica->dia_anticipacion} días de anticipación."
                : 'No se pueden pedir vacaciones de días pasados.', 422);
        }

        $dias = $this->diasHabiles($empleado, $inicio, $fin);
        if ($dias === 0) {
            throw new ErrorNegocio('SIN_DIAS_HABILES', 'En esas fechas no tiene días laborales.', 422);
        }
        if ($politica->dia_maximo_solicitud && $dias > $politica->dia_maximo_solicitud) {
            throw new ErrorNegocio('DIAS_EXCEDIDOS', "Una solicitud puede ser de hasta {$politica->dia_maximo_solicitud} días hábiles.", 422);
        }

        return DB::transaction(function () use ($empleado, $empresa, $politica, $inicio, $fin, $motivo, $usuario, $dias, $autorizada) {
            // Serializa las solicitudes del empleado para que dos a la vez no gasten el mismo saldo.
            Empleado::whereKey($empleado->id)->lockForUpdate()->first();
            $this->generarPeriodos($empleado, $politica);

            $disponible = $this->saldo($empleado)['disponible'];
            if ($dias > $disponible) {
                throw new ErrorNegocio('SALDO_INSUFICIENTE', "Pide {$dias} días y tiene {$this->dias($disponible)} disponibles.", 422);
            }

            $permiso = $this->permisos->registrar($empleado, [
                'tipo_permiso_id' => $this->tipoVacaciones($empresa)->id,
                'fecha_inicio' => $inicio,
                'fecha_fin' => $fin,
                'motivo' => $motivo,
            ], $usuario, autorizado: false);
            $permiso->update(['dia' => $dias]);

            $this->crearPasos($permiso, $empleado, $politica, $usuario);

            if ($autorizada) {
                $permiso->aprobaciones()->where('estatus', AprobacionPermiso::PENDIENTE)->update([
                    'estatus' => AprobacionPermiso::APROBADO,
                    'resuelto_por' => $usuario->id,
                    'fecha_resolucion' => CarbonImmutable::now('UTC'),
                    'comentario' => 'Registrada ya autorizada por Recursos Humanos.',
                ]);
                $this->autorizar($permiso->refresh(), $usuario, null);
            } else {
                $this->avisarPaso($permiso->refresh());
            }

            return $permiso->refresh();
        });
    }

    /** Aprueba el paso actual; si era el último, autoriza y consume el saldo. */
    public function aprobar(PermisoLaboral $permiso, Usuario $usuario, ?string $comentario): PermisoLaboral
    {
        return DB::transaction(function () use ($permiso, $usuario, $comentario) {
            [$permiso, $paso] = $this->pasoActual($permiso);
            $this->asegurarPuedeResolver($permiso, $paso, $usuario);

            $paso->update([
                'estatus' => AprobacionPermiso::APROBADO,
                'resuelto_por' => $usuario->id,
                'fecha_resolucion' => CarbonImmutable::now('UTC'),
                'comentario' => $comentario,
            ]);

            $siguiente = $permiso->aprobaciones()->where('estatus', AprobacionPermiso::PENDIENTE)->orderBy('paso')->first();
            if ($siguiente) {
                $permiso->update(['paso_actual' => $siguiente->paso]);
                $this->avisarEmpleado($permiso, 'avance', null, $usuario->nombre);
                $this->avisarPaso($permiso->refresh());

                return $permiso->refresh();
            }

            return $this->autorizar($permiso, $usuario, $comentario);
        });
    }

    /** Rechaza en el paso actual; termina la solicitud. */
    public function rechazar(PermisoLaboral $permiso, Usuario $usuario, string $comentario): PermisoLaboral
    {
        return DB::transaction(function () use ($permiso, $usuario, $comentario) {
            [$permiso, $paso] = $this->pasoActual($permiso);
            $this->asegurarPuedeResolver($permiso, $paso, $usuario);

            $paso->update([
                'estatus' => AprobacionPermiso::RECHAZADO,
                'resuelto_por' => $usuario->id,
                'fecha_resolucion' => CarbonImmutable::now('UTC'),
                'comentario' => $comentario,
            ]);
            $permiso->update(['paso_actual' => null]);
            $this->avisarEmpleado($permiso, 'rechazada', $comentario, $usuario->nombre);

            return $this->permisos->decidir($permiso, false, $comentario, $usuario);
        });
    }

    /** RH cancela vacaciones pendientes o autorizadas; los días vuelven al saldo. */
    public function cancelar(PermisoLaboral $permiso, string $comentario, Usuario $usuario): PermisoLaboral
    {
        return DB::transaction(function () use ($permiso, $comentario, $usuario) {
            $permiso->usosVacaciones()->delete();
            $permiso->aprobaciones()->where('estatus', AprobacionPermiso::PENDIENTE)->update(['estatus' => AprobacionPermiso::OMITIDO]);
            // Si ya tiene documento en Microsip, RH lo quita en el siguiente envío; si no, ya no hay nada que registrar.
            $permiso->update([
                'paso_actual' => null,
                'estatus_microsip' => match (true) {
                    $permiso->clave_externa !== null => PermisoLaboral::MICROSIP_POR_CANCELAR,
                    $permiso->estatus_microsip !== null => PermisoLaboral::MICROSIP_CANCELADO,
                    default => null,
                },
                'mensaje_microsip' => null,
            ]);
            $this->avisarEmpleado($permiso, 'cancelada', $comentario, $usuario->nombre);

            return $this->permisos->cancelar($permiso, $comentario, $usuario);
        });
    }

    /** El empleado retira su solicitud mientras ningún paso la haya aprobado. */
    public function retirar(PermisoLaboral $permiso): PermisoLaboral
    {
        if ($permiso->aprobaciones()->where('estatus', AprobacionPermiso::APROBADO)->exists()) {
            throw new ErrorNegocio('PERMISO_EN_APROBACION', 'Su jefe ya la aprobó; pida a Recursos Humanos que la cancele.', 422);
        }

        return DB::transaction(function () use ($permiso) {
            $permiso->aprobaciones()->where('estatus', AprobacionPermiso::PENDIENTE)->update(['estatus' => AprobacionPermiso::OMITIDO]);
            $permiso->update(['paso_actual' => null]);

            return $this->permisos->retirar($permiso);
        });
    }

    /** Corrección manual del saldo de un aniversario. */
    public function ajustar(PeriodoVacaciones $periodo, float $dias, string $motivo, Usuario $usuario): AjusteVacaciones
    {
        if ($dias == 0) {
            throw new ErrorNegocio('AJUSTE_VACIO', 'El ajuste debe sumar o restar días.', 422);
        }

        return $periodo->ajustes()->create([
            'empresa_id' => $periodo->empresa_id,
            'empleado_id' => $periodo->empleado_id,
            'dia' => $dias,
            'motivo' => $motivo,
            'usuario_id' => $usuario->id,
        ]);
    }

    /** Puede este usuario resolver el paso actual de esta solicitud. */
    public function puedeResolver(PermisoLaboral $permiso, Usuario $usuario): bool
    {
        $paso = $permiso->aprobaciones->firstWhere('paso', $permiso->paso_actual);
        if (! $paso || $permiso->estatus !== PermisoLaboral::PENDIENTE) {
            return false;
        }

        try {
            $this->asegurarPuedeResolver($permiso, $paso, $usuario);

            return true;
        } catch (ErrorNegocio) {
            return false;
        }
    }

    /**
     * Días hábiles de una solicitud. Las registradas en el flujo genérico de permisos antes de activar el módulo
     * no guardan `dia`: se calculan con sus fechas, el turno y los festivos del empleado.
     */
    public function diasDe(PermisoLaboral $permiso, ?Empleado $empleado = null): float
    {
        if ($permiso->dia !== null) {
            return (float) $permiso->dia;
        }

        return (float) $this->diasHabiles($empleado ?? $permiso->empleado, $permiso->fecha_inicio->toDateString(), $permiso->fecha_fin->toDateString());
    }

    /** Solicitudes de vacaciones pendientes del empleado. */
    private function pendientes(Empleado $empleado): Collection
    {
        return $empleado->permisosLaborales()
            ->where('estatus', PermisoLaboral::PENDIENTE)
            ->whereHas('tipo', fn ($q) => $q->where('clave', 'VAC'))
            ->get(['id', 'empleado_id', 'fecha_inicio', 'fecha_fin', 'dia']);
    }

    private function crearPasos(PermisoLaboral $permiso, Empleado $empleado, PoliticaVacaciones $politica, Usuario $solicitante): void
    {
        $jefe = $empleado->jefeDirecto();
        $usuarioJefe = $jefe?->estaEnAlta() && $jefe->usuario?->activo ? $jefe->usuario : null;
        $pasos = $politica->paso ?: PoliticaVacaciones::PASOS;
        if (! in_array(PoliticaVacaciones::RECURSOS_HUMANOS, $pasos, true) && ! $usuarioJefe) {
            $pasos[] = PoliticaVacaciones::RECURSOS_HUMANOS; // alguien tiene que aprobar
        }

        foreach (array_values($pasos) as $i => $tipo) {
            $omitir = $tipo === PoliticaVacaciones::JEFE_DIRECTO && (! $usuarioJefe || $usuarioJefe->id === $empleado->usuario_id);
            $permiso->aprobaciones()->create([
                'paso' => $i + 1,
                'tipo' => $tipo,
                'aprobador_id' => $tipo === PoliticaVacaciones::JEFE_DIRECTO ? $usuarioJefe?->id : null,
                'estatus' => $omitir ? AprobacionPermiso::OMITIDO : AprobacionPermiso::PENDIENTE,
                'comentario' => $omitir ? 'Sin jefe directo con usuario en Kron.' : null,
            ]);
        }

        $permiso->update(['paso_actual' => $permiso->aprobaciones()->where('estatus', AprobacionPermiso::PENDIENTE)->min('paso')]);
    }

    /** @return array{0: PermisoLaboral, 1: AprobacionPermiso} */
    private function pasoActual(PermisoLaboral $permiso): array
    {
        $permiso = PermisoLaboral::whereKey($permiso->id)->lockForUpdate()->with('empleado.empresa', 'tipo')->firstOrFail();
        if (! $this->esVacaciones($permiso) || $permiso->estatus !== PermisoLaboral::PENDIENTE || ! $permiso->paso_actual) {
            throw new ErrorNegocio('PERMISO_NO_PENDIENTE', 'La solicitud ya no está pendiente.', 422);
        }

        return [$permiso, $permiso->aprobaciones()->where('paso', $permiso->paso_actual)->firstOrFail()];
    }

    private function asegurarPuedeResolver(PermisoLaboral $permiso, AprobacionPermiso $paso, Usuario $usuario): void
    {
        $empleado = $permiso->empleado;
        if ($empleado->usuario_id === $usuario->id) {
            throw new ErrorNegocio('APROBACION_PROPIA', 'Otra persona debe aprobar sus vacaciones.', 403);
        }

        $esRh = $usuario->tienePermiso('vacaciones.autorizar', $empleado->empresa_id) && $this->enAmbito($usuario, $empleado);
        $esJefe = $paso->tipo === PoliticaVacaciones::JEFE_DIRECTO && $paso->aprobador_id === $usuario->id;
        if (! $esJefe && ! $esRh) {
            throw new ErrorNegocio('SIN_AUTORIZACION', $paso->tipo === PoliticaVacaciones::JEFE_DIRECTO
                ? 'Este paso lo aprueba el jefe directo del empleado (o Recursos Humanos en su lugar).'
                : 'Este paso lo aprueba Recursos Humanos.', 403);
        }

        $yaAprobo = $permiso->aprobaciones()->where('estatus', AprobacionPermiso::APROBADO)->where('resuelto_por', $usuario->id)->exists();
        if ($yaAprobo && ! $usuario->esAdministradorCuenta()) {
            throw new ErrorNegocio('APROBACION_DUPLICADA', 'Ya aprobó un paso de esta solicitud; el siguiente lo aprueba otra persona.', 403);
        }
    }

    private function enAmbito(Usuario $usuario, Empleado $empleado): bool
    {
        $departamentos = $usuario->departamentosPermitidos($empleado->empresa_id);

        return $departamentos === null || in_array($empleado->asignacionVigente?->departamento_id, $departamentos, true);
    }

    /** Último paso: consume los días (aniversario más antiguo con saldo) y autoriza; las jornadas se recalculan. */
    private function autorizar(PermisoLaboral $permiso, Usuario $usuario, ?string $comentario): PermisoLaboral
    {
        $empleado = $permiso->empleado;
        $restantes = collect($this->saldo($empleado)['periodos'])->filter(fn ($p) => $p['restante'] > 0)->sortBy('aniversario');

        $porConsumir = (float) $permiso->dia;
        foreach ($restantes as $p) {
            if ($porConsumir <= 0) {
                break;
            }
            $tomar = min($p['restante'], $porConsumir);
            UsoPeriodoVacaciones::create(['permiso_laboral_id' => $permiso->id, 'periodo_vacaciones_id' => $p['id'], 'dia' => $tomar]);
            $porConsumir = round($porConsumir - $tomar, 2);
        }
        if ($porConsumir > 0) {
            throw new ErrorNegocio('SALDO_INSUFICIENTE', 'El empleado ya no tiene saldo suficiente para estas vacaciones.', 422);
        }

        // Con la política "documento", RH la registra después en Microsip con el agente (plan, sección 14.6).
        $documento = $this->politica($empleado->empresa)->envio_microsip === 'documento';
        $permiso->update([
            'paso_actual' => null,
            'estatus_microsip' => $documento ? ($empleado->clave_externa ? PermisoLaboral::MICROSIP_POR_REGISTRAR : PermisoLaboral::MICROSIP_ERROR) : null,
            'mensaje_microsip' => $documento && ! $empleado->clave_externa ? 'El empleado no tiene clave de Microsip; impórtelo desde Microsip.' : null,
        ]);
        $this->avisarEmpleado($permiso, 'autorizada', $comentario, $usuario->nombre);

        return $this->permisos->decidir($permiso, true, $comentario, $usuario);
    }

    /**
     * Correo a quien le toca el paso actual: el jefe directo o Recursos Humanos con el empleado en su ámbito
     * (sin el propio empleado ni quien ya aprobó; los administradores de la cuenta sólo si no hay nadie más).
     */
    private function avisarPaso(PermisoLaboral $permiso): void
    {
        $paso = $permiso->aprobaciones()->where('paso', $permiso->paso_actual)->first();
        if (! $paso) {
            return;
        }

        $empleado = $permiso->empleado;
        if ($paso->aprobador_id) {
            $destinatarios = Usuario::whereKey($paso->aprobador_id)->where('activo', true)->get();
        } else {
            $yaAprobaron = $permiso->aprobaciones()->whereNotNull('resuelto_por')->pluck('resuelto_por')->all();
            $rh = Usuario::where('cuenta_id', $empleado->empresa->cuenta_id)->where('activo', true)
                ->whereKeyNot(array_filter([$empleado->usuario_id, ...$yaAprobaron]))
                ->get()
                ->filter(fn (Usuario $u) => $u->tienePermiso('vacaciones.autorizar', $empleado->empresa_id) && $this->enAmbito($u, $empleado));
            $destinatarios = $rh->reject->esAdministradorCuenta();
            if ($destinatarios->isEmpty()) {
                $destinatarios = $rh;
            }
        }

        Notification::send($destinatarios, new NotificacionVacaciones($permiso, 'por_aprobar'));
    }

    private function avisarEmpleado(PermisoLaboral $permiso, string $tipo, ?string $comentario, ?string $quien): void
    {
        $usuario = $permiso->empleado->usuario;
        if ($usuario?->activo) {
            $usuario->notify(new NotificacionVacaciones($permiso, $tipo, $comentario, $quien));
        }
    }

    private function dias(float $dias): string
    {
        return rtrim(rtrim(number_format($dias, 2, '.', ''), '0'), '.');
    }
}
