<?php

namespace App\Reportes;

use App\Models\AprobacionPermiso;
use App\Models\PermisoLaboral;
use App\Models\PoliticaVacaciones;

/** Solicitudes de vacaciones que tocan el periodo, con quién aprobó cada paso. */
class VacacionesPeriodo extends Reporte
{
    private const ESTATUS = [
        PermisoLaboral::PENDIENTE => 'En aprobación',
        PermisoLaboral::AUTORIZADO => 'Autorizadas',
        PermisoLaboral::RECHAZADO => 'Rechazadas',
        PermisoLaboral::CANCELADO => 'Canceladas',
    ];

    public function clave(): string
    {
        return 'vacaciones';
    }

    public function titulo(): string
    {
        return 'Vacaciones del periodo';
    }

    public function descripcion(): string
    {
        return 'Solicitudes de vacaciones que caen en el periodo: fechas, días hábiles, estado y quién aprobó cada paso.';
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
            'fecha_inicio' => ['Del', 'fecha'],
            'fecha_fin' => ['Al', 'fecha'],
            'dias' => ['Días hábiles', 'numero'],
            'estatus' => ['Estado', 'texto'],
            'jefe' => ['Jefe directo', 'texto'],
            'rh' => ['Recursos Humanos', 'texto'],
            'solicitado' => ['Solicitada', 'fecha_hora'],
            'comentario' => ['Motivo / comentario', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $consulta = PermisoLaboral::query()
            ->whereIn('empresa_id', $contexto->idsEmpresas())
            ->whereIn('empleado_id', $contexto->empleados)
            ->whereHas('tipo', fn ($q) => $q->where('clave', 'VAC'))
            ->enRango($contexto->desde, $contexto->hasta)
            ->with('empleado.asignacionVigente.departamento', 'aprobaciones.resolutor', 'aprobaciones.aprobador')
            ->orderBy('fecha_inicio')
            ->orderBy('id');

        foreach (self::recorrer($consulta) as $p) {
            /** @var PermisoLaboral $p */
            $paso = fn (string $tipo) => $this->paso($p->aprobaciones->firstWhere('tipo', $tipo));

            yield [
                'empresa' => $this->empresaNombre($contexto, $p->empresa_id),
                ...self::empleado($p->empleado),
                'fecha_inicio' => self::fecha($p->fecha_inicio),
                'fecha_fin' => self::fecha($p->fecha_fin),
                'dias' => $p->dia,
                'estatus' => self::ESTATUS[$p->estatus] ?? $p->estatus,
                'jefe' => $paso(PoliticaVacaciones::JEFE_DIRECTO),
                'rh' => $paso(PoliticaVacaciones::RECURSOS_HUMANOS),
                'solicitado' => self::fechaHora($p->fecha_creacion, $contexto->zona($p->empresa_id)),
                'comentario' => $p->comentario ?? $p->motivo,
            ];
        }
    }

    /** "Aprobó Ana", "Pendiente (Ana)", "Omitido"… */
    private function paso(?AprobacionPermiso $a): ?string
    {
        if (! $a) {
            return null;
        }

        return match ($a->estatus) {
            AprobacionPermiso::APROBADO => 'Aprobó '.($a->resolutor?->nombre ?? ''),
            AprobacionPermiso::RECHAZADO => 'Rechazó '.($a->resolutor?->nombre ?? ''),
            AprobacionPermiso::OMITIDO => 'Omitido',
            default => 'Pendiente'.($a->aprobador ? " ({$a->aprobador->nombre})" : ''),
        };
    }

    private function empresaNombre(ContextoReporte $contexto, int $empresaId): string
    {
        return $contexto->empresas[$empresaId]->nombre;
    }
}
