<?php

namespace App\Jobs;

use App\Models\LoteCredenciales;
use App\Servicios\ServicioCredenciales;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Genera las credenciales de un lote en segundo plano: cifrar cientos de contraseñas tarda.
 */
class GenerarLoteCredenciales implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    /**
     * @param  list<int>|null  $departamentosPermitidos  ámbito de quien lo pidió (null = toda la empresa)
     */
    public function __construct(
        public readonly int $loteId,
        public readonly ?array $departamentosPermitidos,
    ) {}

    public function handle(ServicioCredenciales $credenciales): void
    {
        $credenciales->procesarLote(LoteCredenciales::findOrFail($this->loteId), $this->departamentosPermitidos);
    }

    public function failed(?Throwable $error): void
    {
        LoteCredenciales::whereKey($this->loteId)->update([
            'estatus' => LoteCredenciales::FALLIDO,
            'mensaje_error' => 'No se pudo completar la generación. Intente de nuevo.',
        ]);

        report($error);
    }
}
