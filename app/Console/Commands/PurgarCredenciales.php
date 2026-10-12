<?php

namespace App\Console\Commands;

use App\Servicios\ServicioCredenciales;
use Illuminate\Console\Command;

class PurgarCredenciales extends Command
{
    protected $signature = 'credenciales:purgar';

    protected $description = 'Borra las contraseñas de los lotes de credenciales vencidos';

    public function handle(ServicioCredenciales $credenciales): int
    {
        $this->info('Lotes purgados: '.$credenciales->purgarVencidos());

        return self::SUCCESS;
    }
}
