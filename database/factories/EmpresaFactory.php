<?php

namespace Database\Factories;

use App\Models\Cuenta;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Empresa>
 */
class EmpresaFactory extends Factory
{
    protected $model = Empresa::class;

    public function definition(): array
    {
        return [
            'cuenta_id' => Cuenta::factory(),
            'clave' => fake()->unique()->regexify('[A-Z]{3}[0-9]{2}'),
            'nombre' => fake()->company(),
            'zona_horaria' => 'America/Mexico_City',
            'activo' => true,
        ];
    }
}
