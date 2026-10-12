<?php

namespace Database\Factories;

use App\Models\Cuenta;
use App\Models\Plan;
use App\Models\Suscripcion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Suscripcion>
 */
class SuscripcionFactory extends Factory
{
    protected $model = Suscripcion::class;

    public function definition(): array
    {
        return [
            'cuenta_id' => Cuenta::factory(),
            'plan_id' => Plan::factory(),
            'fecha_inicio' => now()->subMonth()->toDateString(),
            'fecha_vencimiento' => now()->addMonths(11)->toDateString(),
            'dias_gracia' => 15,
            'estatus' => Suscripcion::ACTIVA,
        ];
    }

    /** Vence (o venció) en $dias días a partir de hoy; negativo = ya venció. */
    public function venceEn(int $dias): static
    {
        return $this->state([
            'fecha_inicio' => now()->addDays($dias)->subYear()->addDay()->toDateString(),
            'fecha_vencimiento' => now()->addDays($dias)->toDateString(),
        ]);
    }
}
