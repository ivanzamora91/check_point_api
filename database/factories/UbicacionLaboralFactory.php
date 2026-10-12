<?php

namespace Database\Factories;

use App\Models\Empresa;
use App\Models\UbicacionLaboral;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UbicacionLaboral>
 */
class UbicacionLaboralFactory extends Factory
{
    protected $model = UbicacionLaboral::class;

    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'nombre' => 'Oficina '.fake()->unique()->city(),
            'latitud' => 25.6866142,
            'longitud' => -100.3161126,
            'radio_metro' => 150,
            'activo' => true,
        ];
    }
}
