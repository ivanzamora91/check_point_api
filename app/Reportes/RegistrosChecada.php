<?php

namespace App\Reportes;

use App\Models\Empleado;
use App\Models\EventoAsistencia;

/** Checadas originales con el resultado de su validación (método, ubicación, rostro, revisión). */
class RegistrosChecada extends Reporte
{
    private const TIPOS = ['entrada' => 'Entrada', 'salida' => 'Salida', 'salida_comida' => 'Salida a comer', 'regreso_comida' => 'Regreso de comer'];

    private const ESTATUS = ['aceptado' => 'Aceptada', 'pendiente_revision' => 'En revisión', 'rechazado' => 'Rechazada', 'anulado' => 'Anulada'];

    private const METODOS = ['boton' => 'Botón', 'gps' => 'GPS', 'facial' => 'Facial', 'facial_gps' => 'Facial + GPS', 'kiosco' => 'Kiosco', 'manual' => 'Manual'];

    public function clave(): string
    {
        return 'checadas';
    }

    public function titulo(): string
    {
        return 'Registros de checada';
    }

    public function descripcion(): string
    {
        return 'Cada checada original con su método, ubicación, verificación y resultado.';
    }

    public function filtros(): array
    {
        return self::FILTROS_ORGANIZACION;
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha_hora' => ['Fecha y hora', 'fecha_hora'],
            ...self::columnasEmpleado(),
            'tipo' => ['Tipo', 'texto'],
            'metodo' => ['Método', 'texto'],
            'origen' => ['Origen', 'texto'],
            'ubicacion' => ['Ubicación', 'texto'],
            'distancia' => ['Distancia (m)', 'numero'],
            'rostro' => ['Rostro (puntaje)', 'numero'],
            'fuera_linea' => ['Sin conexión', 'texto'],
            'estatus' => ['Resultado', 'texto'],
            'motivo' => ['Motivo', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        foreach ($contexto->empresas as $empresa) {
            [$desde, $hasta] = $contexto->limitesUtc($empresa->id);

            $consulta = EventoAsistencia::query()
                ->where('empresa_id', $empresa->id)
                ->whereIn('empleado_id', $contexto->empleados)
                ->whereBetween('fecha_hora_evento', [$desde, $hasta])
                ->with('empleado.asignacionVigente.departamento', 'ubicacion', 'kiosco', 'verificacionFacial', 'creador')
                ->orderBy('fecha_hora_evento')
                ->orderBy(Empleado::select('numero_empleado')->whereColumn('empleados.id', 'eventos_asistencia.empleado_id'))
                ->orderBy('id');

            foreach (self::recorrer($consulta) as $e) {
                /** @var EventoAsistencia $e */
                yield [
                    'empresa' => $empresa->nombre,
                    'fecha_hora' => self::fechaHora($e->fecha_hora_evento, $empresa->zona_horaria),
                    ...self::empleado($e->empleado),
                    'tipo' => self::TIPOS[$e->tipo] ?? $e->tipo,
                    'metodo' => self::METODOS[$e->metodo] ?? $e->metodo,
                    'origen' => match ($e->origen) {
                        'kiosco' => 'Kiosco '.($e->kiosco?->nombre ?? ''),
                        'manual' => 'Captura de '.($e->creador?->nombre ?? 'RH'),
                        default => 'App',
                    },
                    'ubicacion' => $e->ubicacion?->nombre,
                    'distancia' => $e->distancia_metro,
                    'rostro' => $e->verificacionFacial?->puntaje_coincidencia !== null ? round($e->verificacionFacial->puntaje_coincidencia, 2) : null,
                    'fuera_linea' => $e->es_fuera_linea ? 'Sí' : null,
                    'estatus' => self::ESTATUS[$e->estatus] ?? $e->estatus,
                    'motivo' => $e->motivo,
                ];
            }
        }
    }
}
