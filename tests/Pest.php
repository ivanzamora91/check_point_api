<?php

use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Da acceso a la empresa y asigna un rol plantilla en ella (requiere PermisosSeeder).
 */
function asignarRol(Usuario $usuario, string $claveRol, Empresa $empresa): void
{
    $usuario->empresas()->syncWithoutDetaching([$empresa->id]);

    $rol = Rol::whereNull('cuenta_id')->where('clave', $claveRol)->firstOrFail();
    $usuario->roles()->attach($rol->id, ['empresa_id' => $empresa->id]);
}
