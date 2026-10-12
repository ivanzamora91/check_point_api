<?php

namespace App\Console\Commands;

use App\Exceptions\ErrorNegocio;
use App\Servicios\Facial\ProveedorFacial;
use Illuminate\Console\Command;

class CompararRostros extends Command
{
    protected $signature = 'facial:comparar {imagen_a} {imagen_b}';

    protected $description = 'Compara los rostros de dos fotos e indica si son la misma persona';

    public function handle(ProveedorFacial $motor): int
    {
        try {
            $a = $motor->analizar((string) file_get_contents($this->argument('imagen_a')));
            $b = $motor->analizar((string) file_get_contents($this->argument('imagen_b')));
        } catch (ErrorNegocio $e) {
            $this->error("{$e->codigo}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $similitud = $motor->similitud($a->plantilla, $b->plantilla);
        $umbral = config('facial.umbral_coincidencia');

        $this->table(['', 'Imagen A', 'Imagen B'], [
            ['Confianza de detección', round($a->rostro->confianza, 3), round($b->rostro->confianza, 3)],
            ['Tamaño del rostro (px)', (int) $a->rostro->ladoMenor(), (int) $b->rostro->ladoMenor()],
            ['Tiempo (ms)', (int) $a->milisegundos, (int) $b->milisegundos],
        ]);

        $veredicto = $similitud >= $umbral ? '<info>MISMA PERSONA</info>' : '<comment>PERSONAS DISTINTAS</comment>';
        $this->line(sprintf('Similitud: %.4f (umbral %.3f) → %s', $similitud, $umbral, $veredicto));

        return self::SUCCESS;
    }
}
