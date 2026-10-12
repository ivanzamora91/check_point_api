<?php

namespace App\Console\Commands;

use App\Exceptions\ErrorNegocio;
use App\Servicios\Facial\ProveedorFacial;
use Illuminate\Console\Command;

/**
 * Mide la precisión con fotos reales para calibrar el umbral.
 * Estructura: {carpeta}/{persona}/*.jpg — al menos 2 personas y 2 fotos por persona.
 */
class EvaluarReconocimientoFacial extends Command
{
    protected $signature = 'facial:evaluar {carpeta}';

    protected $description = 'Evalúa precisión y tiempos del reconocimiento facial con una carpeta de fotos por persona';

    public function handle(ProveedorFacial $motor): int
    {
        $personas = glob(rtrim($this->argument('carpeta'), '/\\').'/*', GLOB_ONLYDIR) ?: [];

        if (count($personas) < 2) {
            $this->error('Se necesitan al menos 2 subcarpetas (una por persona).');

            return self::FAILURE;
        }

        $plantillas = [];
        $tiempos = [];

        foreach ($personas as $carpetaPersona) {
            $persona = basename($carpetaPersona);

            foreach (glob($carpetaPersona.'/*.{jpg,jpeg,png,JPG,JPEG,PNG}', GLOB_BRACE) ?: [] as $foto) {
                try {
                    $analisis = $motor->analizar((string) file_get_contents($foto));
                    $plantillas[] = [$persona, basename($foto), $analisis->plantilla];
                    $tiempos[] = $analisis->milisegundos;
                } catch (ErrorNegocio $e) {
                    $this->warn("{$persona}/".basename($foto).": {$e->codigo}");
                }
            }
        }

        $mismas = $distintas = [];
        $total = count($plantillas);

        for ($i = 0; $i < $total; $i++) {
            for ($j = $i + 1; $j < $total; $j++) {
                $similitud = $motor->similitud($plantillas[$i][2], $plantillas[$j][2]);

                if ($plantillas[$i][0] === $plantillas[$j][0]) {
                    $mismas[] = $similitud;
                } else {
                    $distintas[] = $similitud;
                }
            }
        }

        if ($mismas === [] || $distintas === []) {
            $this->error('No hay suficientes fotos válidas para formar pares.');

            return self::FAILURE;
        }

        $umbral = config('facial.umbral_coincidencia');
        $rechazosFalsos = count(array_filter($mismas, fn ($s) => $s < $umbral));
        $aceptacionesFalsas = count(array_filter($distintas, fn ($s) => $s >= $umbral));

        $this->table(['Pares', 'Cantidad', 'Mínima', 'Promedio', 'Máxima'], [
            ['Misma persona', count($mismas), ...self::resumen($mismas)],
            ['Personas distintas', count($distintas), ...self::resumen($distintas)],
        ]);

        $this->line(sprintf('Umbral actual: %.3f', $umbral));
        $this->line(sprintf('Rechazos falsos (misma persona no reconocida): %d de %d', $rechazosFalsos, count($mismas)));
        $this->line(sprintf('Aceptaciones falsas (persona distinta aceptada): %d de %d', $aceptacionesFalsas, count($distintas)));
        $this->line(sprintf('Margen entre grupos: %.4f (mínima misma persona − máxima distintas)', min($mismas) - max($distintas)));
        $this->line(sprintf('Tiempo por foto: %d ms promedio, %d ms máximo', array_sum($tiempos) / count($tiempos), max($tiempos)));

        return self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function resumen(array $valores): array
    {
        return array_map(fn ($v) => sprintf('%.4f', $v), [min($valores), array_sum($valores) / count($valores), max($valores)]);
    }
}
