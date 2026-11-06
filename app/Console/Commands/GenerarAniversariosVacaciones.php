<?php

namespace App\Console\Commands;

use App\Models\Empleado;
use App\Models\PoliticaVacaciones;
use App\Servicios\ServicioVacaciones;
use Illuminate\Console\Command;

/** Cada día: el periodo de vacaciones de quien cumple años de antigüedad (empresas con el módulo activo). */
class GenerarAniversariosVacaciones extends Command
{
    protected $signature = 'vacaciones:aniversarios {--empresa= : Sólo esta empresa (id)}';

    protected $description = 'Crea los periodos de vacaciones de los aniversarios cumplidos';

    public function handle(ServicioVacaciones $vacaciones): int
    {
        $politicas = PoliticaVacaciones::where('activo', true)
            ->when($this->option('empresa'), fn ($q, $id) => $q->where('empresa_id', $id))
            ->with('empresa')
            ->get();

        foreach ($politicas as $politica) {
            $creados = 0;
            Empleado::where('empresa_id', $politica->empresa_id)->enAlta()->with('empresa')
                ->each(function (Empleado $e) use ($vacaciones, $politica, &$creados) {
                    $creados += $vacaciones->generarPeriodos($e, $politica);
                });
            $this->line("{$politica->empresa->clave}: {$creados} periodos nuevos.");
        }

        return self::SUCCESS;
    }
}
