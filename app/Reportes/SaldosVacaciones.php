<?php

namespace App\Reportes;

use App\Models\Empleado;
use App\Models\PoliticaVacaciones;
use App\Servicios\ServicioVacaciones;
use Carbon\CarbonImmutable;

/** Saldo de vacaciones de cada empleado en alta, a hoy (empresas con el control de vacaciones activo). */
class SaldosVacaciones extends Reporte
{
    /** Días que caducan en este plazo se avisan en la columna "Por caducar". */
    private const DIAS_AVISO_CADUCIDAD = 90;

    public function clave(): string
    {
        return 'vacaciones_saldos';
    }

    public function titulo(): string
    {
        return 'Saldo de vacaciones';
    }

    public function descripcion(): string
    {
        return 'Días otorgados, tomados, en aprobación y disponibles de cada empleado a hoy, con su próximo aniversario y lo que caduca pronto.';
    }

    public function permiso(): string
    {
        return 'vacaciones.ver';
    }

    public function filtros(): array
    {
        return self::FILTROS_ORGANIZACION;
    }

    protected function columnasPropias(): array
    {
        return [
            ...self::columnasEmpleado(),
            'fecha_alta' => ['Alta', 'fecha'],
            'antiguedad' => ['Años cumplidos', 'numero'],
            'proximo_aniversario' => ['Próximo aniversario', 'fecha'],
            'otorgado' => ['Otorgados', 'numero'],
            'tomado' => ['Tomados', 'numero'],
            'comprometido' => ['En aprobación', 'numero'],
            'disponible' => ['Disponibles', 'numero'],
            'por_caducar' => ['Por caducar (90 días)', 'numero'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $activas = PoliticaVacaciones::whereIn('empresa_id', $contexto->idsEmpresas())->where('activo', true)->pluck('empresa_id');
        $vacaciones = app(ServicioVacaciones::class);

        $empleados = Empleado::query()
            ->whereIn('id', $contexto->empleados)
            ->whereIn('empresa_id', $activas)
            ->enAlta()
            ->with('empresa', 'asignacionVigente.departamento')
            ->orderBy('empresa_id')
            ->orderByRaw('cast(numero_empleado as unsigned)');

        foreach (self::recorrer($empleados) as $e) {
            /** @var Empleado $e */
            $hoy = CarbonImmutable::now($e->empresa->zona_horaria)->startOfDay();
            $alta = $e->fecha_alta->toImmutable();
            $anios = (int) $alta->diffInYears($hoy);
            $saldo = $vacaciones->saldo($e);
            $limite = $hoy->addDays(self::DIAS_AVISO_CADUCIDAD)->toDateString();

            yield [
                'empresa' => $e->empresa->nombre,
                ...self::empleado($e),
                'fecha_alta' => self::fecha($alta),
                'antiguedad' => $anios,
                'proximo_aniversario' => self::fecha($alta->addYears($anios + 1)),
                'otorgado' => $saldo['otorgado'],
                'tomado' => $saldo['tomado'],
                'comprometido' => $saldo['comprometido'],
                'disponible' => $saldo['disponible'],
                'por_caducar' => collect($saldo['periodos'])
                    ->filter(fn ($p) => ! $p['caducado'] && $p['fecha_caducidad'] !== null && $p['fecha_caducidad'] <= $limite)
                    ->sum('restante'),
            ];
        }
    }
}
