<?php

namespace Database\Seeders;

use App\Enums\TipoUsuario;
use App\Models\Usuario;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Datos base de cualquier ambiente: catálogo de permisos y administrador del sistema.
     * Para datos de prueba locales: php artisan db:seed --class=DemoSeeder
     */
    public function run(): void
    {
        $this->call(PermisosSeeder::class);

        $correo = config('checkpoint.admin_sistema.correo');
        $contrasena = config('checkpoint.admin_sistema.contrasena');

        if (! $correo || ! $contrasena) {
            $this->command?->warn('ADMIN_SISTEMA_CORREO / ADMIN_SISTEMA_CONTRASENA no definidos: no se creó el administrador del sistema.');

            return;
        }

        Usuario::firstOrCreate(['correo' => $correo], [
            'nombre' => 'Administrador del sistema',
            'contrasena' => $contrasena,
            'tipo' => TipoUsuario::Sistema,
            'activo' => true,
        ]);
    }
}
