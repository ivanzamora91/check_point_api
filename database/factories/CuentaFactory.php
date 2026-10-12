<?php

namespace Database\Factories;

use App\Enums\EstatusCuenta;
use App\Models\Cuenta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Cuenta>
 */
class CuentaFactory extends Factory
{
    protected $model = Cuenta::class;

    public function definition(): array
    {
        return [
            'nombre' => fake()->company(),
            'correo_contacto' => fake()->companyEmail(),
            'estatus' => EstatusCuenta::Activa,
        ];
    }

    public function suspendida(): static
    {
        return $this->state(['estatus' => EstatusCuenta::Suspendida, 'fecha_suspension' => now()]);
    }
}
