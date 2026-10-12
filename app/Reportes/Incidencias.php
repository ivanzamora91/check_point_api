<?php

namespace App\Reportes;

use App\Models\Empleado;
use App\Models\Incidencia;

/** Incidencias del periodo con su tipo, estado, empleado y resolución. */
class Incidencias extends Reporte
{
    public const TIPOS = [
        'falta' => 'Falta', 'retardo' => 'Retardo', 'salida_anticipada' => 'Salida anticipada', 'checada_faltante' => 'Checada faltante',
        'comida_excedida' => 'Comida excedida', 'comida_no_registrada' => 'Comida no registrada',
        'trabajo_en_descanso' => 'Trabajo en descanso', 'trabajo_en_festivo' => 'Trabajo en festivo',
    ];

    public function clave(): string
    {
        return 'incidencias';
    }

    public function titulo(): string
    {
        return 'Incidencias';
    }

    public function descripcion(): string
    {
        return 'Tipo, estado, empleado y resolución de cada incidencia.';
    }

    public function filtros(): array
    {
        return [...self::FILTROS_ORGANIZACION, 'incidencia_tipo', 'incidencia_estatus'];
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha' => ['Fecha', 'fecha'],
            ...self::columnasEmpleado(),
            'tipo' => ['Tipo', 'texto'],
            'minutos' => ['Minutos', 'numero'],
            'estatus' => ['Estado', 'texto'],
            'descripcion' => ['Descripción', 'texto'],
            'resolvio' => ['Atendió', 'texto'],
            'comentario' => ['Comentario', 'texto'],
            'fecha_resolucion' => ['Fecha de atención', 'fecha_hora'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $consulta = Incidencia::query()
            ->whereIn('empresa_id', $contexto->idsEmpresas())
            ->whereIn('empleado_id', $contexto->empleados)
            ->whereBetween('fecha', [$contexto->desde, $contexto->hasta])
            ->when($contexto->filtro('incidencia_tipo'), fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->when($contexto->filtro('incidencia_estatus'), fn ($q, $estatus) => $q->where('estatus', $estatus))
            ->with('empleado.asignacionVigente.departamento', 'resolutor')
            ->orderBy('fecha')
            ->orderBy(Empleado::select('numero_empleado')->whereColumn('empleados.id', 'incidencias.empleado_id'))
            ->orderBy('id');

        foreach (self::recorrer($consulta) as $i) {
            /** @var Incidencia $i */
            yield [
                'empresa' => $contexto->empresas[$i->empresa_id]->nombre,
                'fecha' => self::fecha($i->fecha),
                ...self::empleado($i->empleado),
                'tipo' => self::TIPOS[$i->tipo] ?? $i->tipo,
                'minutos' => $i->minuto,
                'estatus' => ucfirst($i->estatus),
                'descripcion' => $i->descripcion,
                'resolvio' => $i->resolutor?->nombre ?? ($i->fecha_resolucion ? 'Sistema' : null),
                'comentario' => $i->comentario_resolucion,
                'fecha_resolucion' => self::fechaHora($i->fecha_resolucion, $contexto->zona($i->empresa_id)),
            ];
        }
    }
}
