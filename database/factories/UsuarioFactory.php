<?php

namespace Database\Factories;

use App\Enums\TipoUsuario;
use App\Models\Cuenta;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<Usuario>
 */
class UsuarioFactory extends Factory
{
    protected $model = Usuario::class;

    protected static ?string $contrasena;

    public function definition(): array
    {
        return [
            'cuenta_id' => Cuenta::factory(),
            'nombre' => fake()->name(),
            'correo' => fake()->unique()->safeEmail(),
            'contrasena' => static::$contrasena ??= Hash::make('Contrasena1'),
            'tipo' => TipoUsuario::Operativo,
            'activo' => true,
        ];
    }

    public function sistema(): static
    {
        return $this->state(['cuenta_id' => null, 'tipo' => TipoUsuario::Sistema]);
    }

    public function administradorCuenta(): static
    {
        return $this->state(['tipo' => TipoUsuario::Cuenta]);
    }

    public function empleado(string $codigoAcceso): static
    {
        return $this->state([
            'tipo' => TipoUsuario::Empleado,
            'correo' => null,
            'codigo_acceso' => $codigoAcceso,
        ]);
    }
}
