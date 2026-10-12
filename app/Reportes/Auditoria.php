<?php

namespace App\Reportes;

use App\Models\Auditoria as RegistroAuditoria;
use Illuminate\Support\Str;

/** Bitácora: cambios, responsables, fechas y motivos. Requiere el permiso de auditoría. */
class Auditoria extends Reporte
{
    private const ACCIONES = ['crear' => 'Alta', 'actualizar' => 'Cambio', 'eliminar' => 'Eliminación'];

    public function clave(): string
    {
        return 'auditoria';
    }

    public function titulo(): string
    {
        return 'Auditoría';
    }

    public function descripcion(): string
    {
        return 'Cambios realizados en el sistema: quién, cuándo, qué cambió y por qué.';
    }

    public function permiso(): string
    {
        return 'auditoria.ver';
    }

    /** Se filtra por empresa y periodo; los filtros de empleados no aplican. */
    public function filtros(): array
    {
        return [];
    }

    protected function columnasPropias(): array
    {
        return [
            'fecha_hora' => ['Fecha y hora', 'fecha_hora'],
            'usuario' => ['Usuario', 'texto'],
            'accion' => ['Acción', 'texto'],
            'entidad' => ['Registro', 'texto'],
            'cambios' => ['Cambios', 'texto'],
            'motivo' => ['Motivo', 'texto'],
            'ip' => ['IP', 'texto'],
        ];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        foreach ($contexto->empresas as $empresa) {
            [$desde, $hasta] = $contexto->limitesUtc($empresa->id);

            $consulta = RegistroAuditoria::query()
                ->where('empresa_id', $empresa->id)
                ->whereBetween('fecha_creacion', [$desde, $hasta])
                ->with('usuario')
                ->orderBy('fecha_creacion')
                ->orderBy('id');

            foreach (self::recorrer($consulta) as $a) {
                yield [
                    'empresa' => $empresa->nombre,
                    'fecha_hora' => self::fechaHora($a->fecha_creacion?->toImmutable(), $empresa->zona_horaria),
                    'usuario' => $a->usuario?->nombre ?? 'Sistema',
                    'accion' => self::ACCIONES[$a->accion] ?? Str::headline($a->accion),
                    'entidad' => trim(Str::headline(class_basename((string) $a->entidad)).' #'.$a->entidad_id, ' #'),
                    'cambios' => self::resumirCambios($a->valor_anterior, $a->valor_nuevo),
                    'motivo' => $a->motivo,
                    'ip' => $a->ip,
                ];
            }
        }
    }

    /** "estatus: alta → baja; puesto_id: 3 → 5" (sólo los campos que cambiaron). */
    private static function resumirCambios(?array $anterior, ?array $nuevo): ?string
    {
        if (! $nuevo) {
            return null;
        }

        $partes = [];
        foreach ($nuevo as $campo => $valor) {
            $antes = $anterior[$campo] ?? null;
            $texto = fn ($v) => is_scalar($v) || $v === null ? Str::limit((string) ($v ?? '∅'), 40) : '…';
            $partes[] = $anterior !== null ? "{$campo}: {$texto($antes)} → {$texto($valor)}" : "{$campo}: {$texto($valor)}";
        }

        return Str::limit(implode('; ', $partes), 500);
    }
}
