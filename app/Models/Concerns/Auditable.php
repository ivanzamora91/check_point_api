<?php

namespace App\Models\Concerns;

use App\Servicios\ServicioAuditoria;
use Illuminate\Support\Arr;

/**
 * Registra en `auditorias` las altas, cambios y eliminaciones del modelo.
 * Los modelos pueden sobrescribir camposNoAuditables() para ignorar columnas.
 */
trait Auditable
{
    private const CAMPOS_SENSIBLES = ['contrasena', 'token_recordar'];

    public static function bootAuditable(): void
    {
        static::created(function (self $modelo) {
            app(ServicioAuditoria::class)->registrar(
                'crear', $modelo, valorNuevo: $modelo->valoresAuditables($modelo->getAttributes()),
            );
        });

        static::updated(function (self $modelo) {
            $cambios = $modelo->valoresAuditables($modelo->getChanges());

            if ($cambios === []) {
                return;
            }

            app(ServicioAuditoria::class)->registrar(
                'actualizar',
                $modelo,
                valorAnterior: Arr::only($modelo->getOriginal(), array_keys($cambios)),
                valorNuevo: $cambios,
            );
        });

        static::deleted(function (self $modelo) {
            app(ServicioAuditoria::class)->registrar('eliminar', $modelo);
        });
    }

    public function camposNoAuditables(): array
    {
        return [];
    }

    private function valoresAuditables(array $valores): array
    {
        $ignorar = [static::UPDATED_AT, ...$this->camposNoAuditables()];

        $valores = Arr::except($valores, $ignorar);

        foreach (self::CAMPOS_SENSIBLES as $campo) {
            if (array_key_exists($campo, $valores)) {
                $valores[$campo] = '[oculto]';
            }
        }

        return $valores;
    }
}
