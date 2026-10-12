<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Servicios\ServicioCalculoAsistencia;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Cálculo nocturno: cierra el día anterior de cada empresa operando (faltas, salidas faltantes).
 * Los días con checadas ya se calculan al momento; esta corrida cubre los días sin ninguna checada.
 */
class CalcularAsistenciaDiaria extends Command
{
    protected $signature = 'asistencia:calcular
        {--fecha= : Día a calcular (AAAA-MM-DD); por omisión, ayer en la zona de cada empresa}
        {--empresa= : Sólo esta empresa (id)}';

    protected $description = 'Calcula las jornadas e incidencias del día anterior de todas las empresas';

    public function handle(ServicioCalculoAsistencia $calculo): int
    {
        $empresas = Empresa::query()
            ->where('activo', true)
            ->when($this->option('empresa'), fn ($q, $id) => $q->whereKey($id))
            ->with('cuenta')
            ->get()
            ->filter(fn (Empresa $e) => $e->cuenta?->permiteOperar());

        foreach ($empresas as $empresa) {
            $fecha = $this->option('fecha') ?? CarbonImmutable::now($empresa->zona_horaria)->subDay()->toDateString();

            $ejecucion = $calculo->procesar($calculo->iniciar($empresa, $fecha, $fecha, motivo: 'Cálculo automático diario'));

            $this->line("{$empresa->clave} {$fecha}: {$ejecucion->jornada_calculada} jornadas, {$ejecucion->jornada_modificada} con cambios.");
        }

        return self::SUCCESS;
    }
}
