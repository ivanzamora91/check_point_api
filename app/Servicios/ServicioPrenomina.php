<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Incidencia;
use App\Models\Jornada;
use App\Models\PoliticaVacaciones;
use App\Models\SolicitudTiempoExtra;
use App\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Prenómina para Microsip (plan, sección 13.3): por empleado, lo que se escribiría en la excepción de una nómina.
 *
 * - Faltas (días): incidencias de falta abiertas o resueltas (las justificadas o descartadas no descuentan)
 *   y días de permiso sin goce. Las incapacidades no: Microsip las toma de su carpeta de incapacidades.
 * - Faltas (minutos): retardos y salidas anticipadas abiertos o resueltos, como falta parcial (opcional).
 * - Horas extra: sólo las autorizadas, con el número de días en que hubo.
 * - Vacaciones: días laborales cubiertos por permisos autorizados de tipo VAC, uno por permiso.
 *
 * Sólo se exporta a quien tiene algo que escribir y clave de Microsip (importación). Lo que no está listo
 * (incidencias sin atender, checadas en revisión, extra sin autorizar) se avisa pero no detiene la exportación.
 */
class ServicioPrenomina
{
    public const CLAVE_VACACIONES = 'VAC';

    public const CLAVE_INCAPACIDAD = 'INC';

    /** Tipos de incidencia que descuentan; sólo si siguen abiertas o RH las resolvió (no justificadas ni descartadas). */
    private const DESCUENTAN = [Incidencia::ABIERTA, Incidencia::RESUELTA];

    /** Límites de la excepción de Microsip (FALTAS en texto DDHMM, HORAS_EXT en HHMM). */
    private const MAXIMO_MINUTOS_FALTA = 599;

    private const MAXIMO_MINUTOS_EXTRA = 5999;

    /** La exportación reemplaza todo lo que Kron escribió en la nómina: debe abarcar a toda la empresa. */
    public function validarAlcance(Usuario $usuario, Empresa $empresa): void
    {
        if ($usuario->departamentosPermitidos($empresa->id) !== null) {
            throw new ErrorNegocio('PRENOMINA_SIN_ALCANCE', 'La prenómina abarca a toda la empresa; su usuario sólo ve algunas áreas.', 403);
        }
    }

    /**
     * @return array{periodo: array, avisos: list<string>, empleados: list<array>, resumen: array<string, int>}
     */
    public function calcular(Empresa $empresa, string $inicio, string $fin, bool $descontarRetardos = true): array
    {
        if ($fin < $inicio || CarbonImmutable::parse($inicio)->diffInDays(CarbonImmutable::parse($fin)) > 31) {
            throw new ErrorNegocio('PERIODO_INVALIDO', 'El periodo debe tener entre 1 y 32 días.', 422);
        }

        $jornadas = Jornada::query()->vigentes()
            ->where('empresa_id', $empresa->id)
            ->whereBetween('fecha', [$inicio, $fin])
            ->with('permiso.tipo:id,clave,nombre,es_con_goce')
            ->orderBy('fecha')
            ->get()
            ->groupBy('empleado_id');

        $incidencias = Incidencia::query()
            ->where('empresa_id', $empresa->id)
            ->whereBetween('fecha', [$inicio, $fin])
            ->whereIn('tipo', [Incidencia::FALTA, Incidencia::RETARDO, Incidencia::SALIDA_ANTICIPADA])
            ->whereIn('estatus', [...self::DESCUENTAN])
            ->get()
            ->groupBy('empleado_id');

        $abiertas = Incidencia::query()
            ->where('empresa_id', $empresa->id)
            ->whereBetween('fecha', [$inicio, $fin])
            ->where('estatus', Incidencia::ABIERTA)
            ->selectRaw('empleado_id, count(*) as total')
            ->groupBy('empleado_id')
            ->pluck('total', 'empleado_id');

        $extraPendiente = SolicitudTiempoExtra::query()
            ->where('empresa_id', $empresa->id)
            ->whereBetween('fecha', [$inicio, $fin])
            ->where('estatus', SolicitudTiempoExtra::PENDIENTE)
            ->selectRaw('empleado_id, count(*) as total')
            ->groupBy('empleado_id')
            ->pluck('total', 'empleado_id');

        $empleados = Empleado::where('empresa_id', $empresa->id)
            ->whereIn('id', $jornadas->keys()->merge($incidencias->keys())->unique())
            ->with('asignacionVigente.departamento:id,nombre')
            ->get()
            ->sortBy('numero_empleado', SORT_NATURAL);

        // Con la política "documento", las vacaciones ya están (o deben estar) registradas en Microsip.
        $politica = PoliticaVacaciones::where('empresa_id', $empresa->id)->first();
        $conDocumento = $politica?->activo && $politica->envio_microsip === 'documento';

        $renglones = [];
        foreach ($empleados as $empleado) {
            $renglon = $this->renglon(
                $empleado,
                $jornadas->get($empleado->id, collect()),
                $incidencias->get($empleado->id, collect()),
                (int) ($abiertas[$empleado->id] ?? 0),
                (int) ($extraPendiente[$empleado->id] ?? 0),
                $descontarRetardos,
                $conDocumento,
            );
            if ($renglon !== null) {
                $renglones[] = $renglon;
            }
        }

        $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();
        $avisos = [];
        if ($fin >= $hoy) {
            $avisos[] = 'El periodo no ha terminado: los días que faltan todavía no tienen asistencia calculada.';
        }

        $exportables = array_filter($renglones, fn ($r) => $r['exportable']);

        return [
            'periodo' => ['fecha_inicial' => $inicio, 'fecha_final' => $fin, 'descontar_retardos' => $descontarRetardos],
            'avisos' => $avisos,
            'empleados' => $renglones,
            'resumen' => [
                'empleados' => count($renglones),
                'exportables' => count($exportables),
                'con_faltas' => count(array_filter($exportables, fn ($r) => $r['faltas'] !== null)),
                'con_horas_extra' => count(array_filter($exportables, fn ($r) => $r['horas_extra'] !== null)),
                'con_vacaciones' => count(array_filter($exportables, fn ($r) => $r['vacaciones'] !== [])),
                'no_exportables' => count($renglones) - count($exportables),
                'con_avisos' => count(array_filter($renglones, fn ($r) => $r['avisos'] !== [])),
            ],
        ];
    }

    /**
     * Lo que va a la orden de exportar (formato del agente): sólo exportables con algo que escribir.
     *
     * @param  list<int>  $excluir  ids de empleados de Kron que RH quitó
     * @return list<array<string, mixed>>
     */
    public function lote(array $prenomina, array $excluir = []): array
    {
        $lote = [];
        foreach ($prenomina['empleados'] as $r) {
            if (! $r['exportable'] || in_array($r['empleado_id'], $excluir, true)) {
                continue;
            }
            $lote[] = array_filter([
                'empleado_id' => (int) $r['clave_externa'],
                'faltas' => $r['faltas'],
                'horas_extra' => $r['horas_extra'],
                'vacaciones' => $r['vacaciones'] ?: null,
            ], fn ($v) => $v !== null);
        }

        return $lote;
    }

    /**
     * @param  Collection<int, Jornada>  $jornadas
     * @param  Collection<int, Incidencia>  $incidencias
     */
    private function renglon(Empleado $empleado, Collection $jornadas, Collection $incidencias, int $abiertas, int $extraPendiente, bool $descontarRetardos, bool $conDocumento = false): ?array
    {
        $avisos = [];

        // Faltas: un día por fecha con falta; más los días de permiso sin goce (menos incapacidad).
        $diasFalta = $incidencias->where('tipo', Incidencia::FALTA)->pluck('fecha')->map(fn ($f) => $f->toDateString())->unique();
        $sinGoce = $jornadas->filter(fn (Jornada $j) => $j->tipo_dia === 'laboral' && $j->permiso && ! $j->permiso->tipo->es_con_goce
            && $j->permiso->tipo->clave !== self::CLAVE_INCAPACIDAD)->pluck('fecha')->map(fn ($f) => $f->toDateString());
        $dias = $diasFalta->merge($sinGoce)->unique()->count();

        $minutos = $descontarRetardos
            ? (int) $incidencias->whereIn('tipo', [Incidencia::RETARDO, Incidencia::SALIDA_ANTICIPADA])->sum('minuto')
            : 0;

        $exportable = true;
        if ($minutos > self::MAXIMO_MINUTOS_FALTA) {
            $avisos[] = 'Retardos y salidas anticipadas suman más de 9:59 h; capture la falta parcial en Microsip.';
            $exportable = false;
        }

        // Horas extra autorizadas.
        $conExtra = $jornadas->filter(fn (Jornada $j) => ($j->minuto_extra_autorizado ?? 0) > 0);
        $minutosExtra = (int) $conExtra->sum('minuto_extra_autorizado');
        if ($minutosExtra > self::MAXIMO_MINUTOS_EXTRA) {
            $avisos[] = 'Más de 99:59 h de extra en el periodo; revise las autorizaciones.';
            $exportable = false;
        }
        $sinAutorizar = (int) $jornadas->filter(fn (Jornada $j) => $j->minuto_extra_calculado > 0 && $j->minuto_extra_autorizado === null)->sum('minuto_extra_calculado');
        if ($sinAutorizar > 0 || $extraPendiente > 0) {
            $avisos[] = sprintf('%s de extra sin autorizar: no se exporta.', self::duracion($sinAutorizar));
        }

        // Vacaciones: días laborales de cada permiso de vacaciones, con su primer y último día en el periodo.
        $vacaciones = $jornadas
            ->filter(fn (Jornada $j) => $j->tipo_dia === 'laboral' && $j->permiso?->tipo->clave === self::CLAVE_VACACIONES)
            ->groupBy('permiso_laboral_id')
            ->map(fn (Collection $dias) => array_filter([
                'fecha_inicial' => $dias->first()->fecha->toDateString(),
                'fecha_final' => $dias->last()->fecha->toDateString(),
                'dias' => $dias->count(),
                // Documento que RH ya registró en Microsip: el agente sólo pone los días en la excepción.
                'vacaciones_id' => $conDocumento && $dias->first()->permiso->clave_externa ? (int) $dias->first()->permiso->clave_externa : null,
            ], fn ($v) => $v !== null))
            ->values()
            ->all();
        if ($conDocumento && collect($vacaciones)->contains(fn ($v) => ! isset($v['vacaciones_id']))) {
            $avisos[] = 'Tiene vacaciones sin registrar en Microsip: regístrelas en Asistencia → Vacaciones → Microsip.';
            $exportable = false;
        }
        if (collect($vacaciones)->contains(fn ($v) => $v['dias'] > 6)) {
            $avisos[] = 'Un periodo de vacaciones tiene más de 6 días laborales en la nómina; Microsip sólo acepta hasta 6 por semana.';
            $exportable = false;
        }

        $incapacidad = $jornadas->filter(fn (Jornada $j) => $j->permiso?->tipo->clave === self::CLAVE_INCAPACIDAD);
        if ($incapacidad->isNotEmpty()) {
            $avisos[] = sprintf('Incapacidad (%d %s): regístrela en Microsip, en la carpeta de incapacidades.', $incapacidad->count(), $incapacidad->count() === 1 ? 'día' : 'días');
        }

        if ($abiertas > 0) {
            $avisos[] = sprintf('%d %s sin atender.', $abiertas, $abiertas === 1 ? 'incidencia' : 'incidencias');
        }
        $enRevision = $jornadas->filter(fn (Jornada $j) => $j->estatus === 'en_revision' || $j->tiene_pendiente)->count();
        if ($enRevision > 0) {
            $avisos[] = sprintf('%d %s con checadas en revisión.', $enRevision, $enRevision === 1 ? 'día' : 'días');
        }

        $faltas = $dias > 0 || $minutos > 0 ? ['dias' => min($dias, 7), 'minutos' => $minutos] : null;
        $horasExtra = $minutosExtra > 0 ? ['minutos' => $minutosExtra, 'dias' => min($conExtra->count(), 7)] : null;

        if ($faltas === null && $horasExtra === null && $vacaciones === [] && $avisos === []) {
            return null; // nada que escribir ni que avisar
        }

        if ($empleado->clave_externa === null) {
            $avisos[] = 'Sin clave de Microsip: impórtelo desde Microsip para poder exportarlo.';
            $exportable = false;
        }
        if ($faltas === null && $horasExtra === null && $vacaciones === []) {
            $exportable = false; // sólo avisos: no hay excepción que escribir
        }

        return [
            'empleado_id' => $empleado->id,
            'clave_externa' => $empleado->clave_externa,
            'numero' => $empleado->numero_empleado,
            'nombre' => $empleado->nombreCompleto(),
            'departamento' => $empleado->asignacionVigente?->departamento?->nombre,
            'faltas' => $faltas,
            'horas_extra' => $horasExtra,
            'vacaciones' => $vacaciones,
            'avisos' => $avisos,
            'exportable' => $exportable,
        ];
    }

    private static function duracion(int $minutos): string
    {
        return sprintf('%d:%02d h', intdiv($minutos, 60), $minutos % 60);
    }
}
