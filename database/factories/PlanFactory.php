<?php

namespace Database\Factories;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    public function definition(): array
    {
        return [
            'nombre' => 'Plan '.fake()->unique()->word(),
            'limite_empresa' => 3,
            'limite_empleado' => 200,
            'incluye_facial' => false,
            'incluye_kiosco' => false,
            'activo' => true,
        ];
    }
}
