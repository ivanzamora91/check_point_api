<?php

namespace App\Support;

use OnnxRuntime\Vendor;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Instala la librería nativa de ONNX Runtime que usa el motor facial (ankane/onnxruntime vía FFI).
 *
 * El paquete la descarga de las releases de github.com/microsoft/onnxruntime, que dejaron de estar disponibles
 * (404 desde noviembre de 2026). Aquí se toma del paquete oficial de Microsoft en NuGet (Microsoft.ML.OnnxRuntime),
 * que trae la misma librería (mismo SHA-256 en win-x64 1.31.0), y se coloca donde el paquete la busca
 * (Vendor::defaultLib()), así que el motor no cambia.
 *
 * No depende de Laravel: también lo llama Composer al instalar (composer.json → post-install-cmd).
 */
class InstaladorOnnxRuntime
{
    /** SHA-256 del .nupkg de NuGet por versión. Al actualizar ankane/onnxruntime hay que agregar la nueva. */
    public const SHA256_NUGET = [
        '1.31.0' => '7e35fdb4f5adb62f01e60798e2e5ed05108f5fbbe1cca03fbcc37903cf7c5e3b',
    ];

    private const URL_NUGET = 'https://api.nuget.org/v3-flatcontainer/microsoft.ml.onnxruntime/{v}/microsoft.ml.onnxruntime.{v}.nupkg';

    /** Llamado por Composer: instala si falta y nunca detiene la instalación (el resto del sistema no lo necesita). */
    public static function composer($evento = null): void
    {
        try {
            self::instalar(fn (string $linea) => print ($linea."\n"));
        } catch (Throwable $e) {
            echo "✘ ONNX Runtime no se instaló: {$e->getMessage()}\n";
            echo "  El reconocimiento facial y el kiosco no funcionarán hasta correr: php artisan facial:instalar-onnxruntime\n";
        }
    }

    /**
     * @param  callable(string): void  $log
     * @return bool true si la descargó; false si ya estaba instalada
     */
    public static function instalar(callable $log, bool $forzar = false): bool
    {
        $destino = Vendor::defaultLib();

        if (is_file($destino) && ! $forzar) {
            $log('✔ ONNX Runtime '.Vendor::VERSION.' ya está instalado');

            return false;
        }

        $version = Vendor::VERSION;
        $esperado = self::SHA256_NUGET[$version]
            ?? throw new RuntimeException("Falta el SHA-256 de NuGet para ONNX Runtime {$version} en InstaladorOnnxRuntime::SHA256_NUGET.");
        $entrada = 'runtimes/'.self::plataforma().'/native/'.self::archivoNativo();

        $temporal = tempnam(sys_get_temp_dir(), 'onnxruntime').'.nupkg';

        try {
            $log("Descargando ONNX Runtime {$version} desde NuGet (Microsoft.ML.OnnxRuntime, ~160 MB)…");
            self::descargar(str_replace('{v}', $version, self::URL_NUGET), $temporal);

            $hash = hash_file('sha256', $temporal);
            if (! hash_equals($esperado, $hash)) {
                throw new RuntimeException("el SHA-256 del paquete no coincide ({$hash}).");
            }

            self::extraer($temporal, $entrada, $destino);
        } finally {
            @unlink($temporal);
        }

        $log("✔ ONNX Runtime {$version} instalado en {$destino}");

        return true;
    }

    /** Identificador de NuGet para la plataforma, en línea con las que soporta ankane/onnxruntime. */
    private static function plataforma(): string
    {
        $maquina = strtolower(php_uname('m'));

        return match (PHP_OS_FAMILY) {
            'Windows' => 'win-x64',
            'Darwin' => $maquina === 'x86_64'
                ? throw new RuntimeException('NuGet no trae ONNX Runtime para Mac Intel; instálelo con `brew install onnxruntime`.')
                : 'osx-arm64',
            default => $maquina === 'x86_64' ? 'linux-x64' : 'linux-arm64',
        };
    }

    private static function archivoNativo(): string
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => 'onnxruntime.dll',
            'Darwin' => 'libonnxruntime.dylib',
            default => 'libonnxruntime.so',
        };
    }

    private static function descargar(string $url, string $archivo): void
    {
        $contexto = stream_context_create(['http' => [
            'follow_location' => 1,
            'timeout' => 600,
            'user_agent' => 'Kron (instalador de ONNX Runtime)',
        ]]);

        $origen = @fopen($url, 'rb', false, $contexto);
        if ($origen === false) {
            throw new RuntimeException("no se pudo descargar {$url}.");
        }

        $salida = fopen($archivo, 'wb');
        try {
            stream_copy_to_stream($origen, $salida);
        } finally {
            fclose($origen);
            fclose($salida);
        }
    }

    /** Copia una sola entrada del .nupkg (es un zip) al destino, sin extraer el resto. */
    private static function extraer(string $paquete, string $entrada, string $destino): void
    {
        if (! is_dir(dirname($destino)) && ! mkdir(dirname($destino), 0775, true)) {
            throw new RuntimeException('no se pudo crear '.dirname($destino).'.');
        }

        $origen = class_exists(ZipArchive::class)
            ? 'zip://'.$paquete.'#'.$entrada
            : 'phar://'.$paquete.'/'.$entrada;

        if (! @copy($origen, $destino)) {
            throw new RuntimeException("el paquete no contiene {$entrada} o no se pudo escribir {$destino}.");
        }
    }
}
