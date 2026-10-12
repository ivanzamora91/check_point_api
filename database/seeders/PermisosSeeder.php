<?php

namespace Database\Seeders;

use App\Models\Permiso;
use App\Models\Rol;
use App\Support\CatalogoPermisos;
use Illuminate\Database\Seeder;

/**
 * Sincroniza permisos y roles plantilla con App\Support\CatalogoPermisos. Se puede ejecutar varias veces.
 */
class PermisosSeeder extends Seeder
{
    public function run(): void
    {
        foreach (CatalogoPermisos::PERMISOS as $modulo => $permisos) {
            foreach ($permisos as $clave => $descripcion) {
                Permiso::updateOrCreate(['clave' => $clave], ['modulo' => $modulo, 'descripcion' => $descripcion]);
            }
        }

        Permiso::whereNotIn('clave', CatalogoPermisos::claves())->delete();

        foreach (CatalogoPermisos::ROLES as $clave => $definicion) {
            $rol = Rol::updateOrCreate(
                ['cuenta_id' => null, 'clave' => $clave],
                ['nombre' => $definicion['nombre'], 'descripcion' => $definicion['descripcion'], 'es_sistema' => true],
            );

            $permisos = $definicion['permisos'] === '*'
                ? Permiso::pluck('id')
                : Permiso::whereIn('clave', $definicion['permisos'])->pluck('id');

            $rol->permisos()->sync($permisos);
        }
    }
}
