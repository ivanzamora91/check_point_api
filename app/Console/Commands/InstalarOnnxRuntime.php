<?php

namespace App\Console\Commands;

use App\Support\InstaladorOnnxRuntime;
use Illuminate\Console\Command;
use Throwable;

class InstalarOnnxRuntime extends Command
{
    protected $signature = 'facial:instalar-onnxruntime {--forzar : Vuelve a descargarla aunque ya exista}';

    protected $description = 'Instala la librería nativa de ONNX Runtime para el reconocimiento facial (desde NuGet, verificando SHA-256)';

    public function handle(): int
    {
        try {
            InstaladorOnnxRuntime::instalar(fn (string $linea) => $this->line($linea), (bool) $this->option('forzar'));
        } catch (Throwable $e) {
            $this->error('No se instaló ONNX Runtime: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
