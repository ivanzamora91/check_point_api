<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class DescargarModelosFaciales extends Command
{
    protected $signature = 'facial:descargar-modelos {--forzar : Vuelve a descargar aunque ya existan}';

    protected $description = 'Descarga los modelos ONNX de reconocimiento facial (OpenCV Zoo) y verifica su SHA-256';

    public function handle(): int
    {
        foreach (config('facial.modelos') as $clave => $modelo) {
            $archivo = $modelo['archivo'];

            if (is_file($archivo) && ! $this->option('forzar')) {
                $this->verificar($clave, $archivo, $modelo['sha256']);

                continue;
            }

            $this->info("Descargando {$clave}…");
            @mkdir(dirname($archivo), 0775, true);

            Http::timeout(600)->retry(3, 2000)->sink($archivo)->get($modelo['url'])->throw();

            if (! $this->verificar($clave, $archivo, $modelo['sha256'])) {
                @unlink($archivo);

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function verificar(string $clave, string $archivo, ?string $esperado): bool
    {
        $hash = hash_file('sha256', $archivo);

        if ($esperado && ! hash_equals($esperado, $hash)) {
            $this->error("{$clave}: SHA-256 no coincide ({$hash}).");

            return false;
        }

        $estado = $esperado ? 'verificado' : 'sin hash configurado';
        $this->line("{$clave}: {$hash} ({$estado})");

        return true;
    }
}
