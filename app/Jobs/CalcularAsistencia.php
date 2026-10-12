<?php

namespace App\Jobs;

use App\Models\EjecucionCalculo;
use App\Servicios\ServicioCalculoAsistencia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Corrida grande del motor de cálculo (muchos empleados o muchos días). */
class CalcularAsistencia implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly int $ejecucionId) {}

    public function handle(ServicioCalculoAsistencia $calculo): void
    {
        $ejecucion = EjecucionCalculo::find($this->ejecucionId);

        if ($ejecucion?->estatus === EjecucionCalculo::EN_PROCESO) {
            $calculo->procesar($ejecucion);
        }
    }
}
