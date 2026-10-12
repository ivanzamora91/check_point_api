<?php

namespace Database\Factories;

use App\Models\Empleado;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Empleado sin asignación ni movimientos (para eso usar ServicioEmpleados::alta).
 *
 * @extends Factory<Empleado>
 */
class EmpleadoFactory extends Factory
{
    protected $model = Empleado::class;

    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'numero_empleado' => (string) fake()->unique()->numberBetween(1000, 999999),
            'nombre' => fake()->firstName(),
            'apellido_paterno' => fake()->lastName(),
            'apellido_materno' => fake()->lastName(),
            'estatus' => Empleado::ALTA,
            'fecha_alta' => '2025-01-01',
        ];
    }
}
