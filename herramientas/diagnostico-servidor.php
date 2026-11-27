<?php

/**
 * Diagnóstico del servidor para Kron (pensado para hostings con cPanel, sin consola).
 *
 * Uso:
 *   1. Cambie CLAVE por una palabra larga que sólo usted conozca.
 *   2. Ajuste RUTA_API a la carpeta donde subió la API (la que tiene artisan, vendor y storage).
 *   3. Súbalo a public_html y ábralo: https://su-dominio/diagnostico-servidor.php?clave=SU_CLAVE
 *   4. BÓRRELO del servidor al terminar.
 *
 * No lee .env ni muestra contraseñas. El botón "Instalar ONNX Runtime" descarga la librería oficial de
 * Microsoft desde NuGet (verifica SHA-256) y la deja donde la busca la API, igual que composer install.
 */

const CLAVE = 'cambie-esta-clave';
const RUTA_API = __DIR__.'/../check_point_api';

const ONNX_VERSION = '1.31.0';
const ONNX_SHA256_NUGET = '7e35fdb4f5adb62f01e60798e2e5ed05108f5fbbe1cca03fbcc37903cf7c5e3b';
const ONNX_URL_NUGET = 'https://api.nuget.org/v3-flatcontainer/microsoft.ml.onnxruntime/1.31.0/microsoft.ml.onnxruntime.1.31.0.nupkg';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');

if (CLAVE === 'cambie-esta-clave' || ! hash_equals(CLAVE, (string) ($_GET['clave'] ?? ''))) {
    http_response_code(403);
    exit('Acceso denegado. Configure CLAVE en el archivo y ábralo con ?clave=...');
}

/* ---------- Plataforma y rutas ---------- */
$esWindows = PHP_OS_FAMILY === 'Windows';
$maquina = strtolower(php_uname('m'));
if ($esWindows) {
    $plataforma = ['carpeta' => 'onnxruntime-win-x64-'.ONNX_VERSION, 'lib' => 'onnxruntime.dll', 'nuget' => 'runtimes/win-x64/native/onnxruntime.dll'];
} elseif (PHP_OS_FAMILY === 'Linux' && $maquina === 'x86_64') {
    $plataforma = ['carpeta' => 'onnxruntime-linux-x64-'.ONNX_VERSION, 'lib' => 'libonnxruntime.so.'.ONNX_VERSION, 'nuget' => 'runtimes/linux-x64/native/libonnxruntime.so'];
} elseif (PHP_OS_FAMILY === 'Linux') {
    $plataforma = ['carpeta' => 'onnxruntime-linux-aarch64-'.ONNX_VERSION, 'lib' => 'libonnxruntime.so.'.ONNX_VERSION, 'nuget' => 'runtimes/linux-arm64/native/libonnxruntime.so'];
} else {
    $plataforma = null;
}
$rutaApi = realpath(RUTA_API) ?: RUTA_API;
$rutaLib = $plataforma ? $rutaApi.'/vendor/ankane/onnxruntime/lib/'.$plataforma['carpeta'].'/lib/'.$plataforma['lib'] : null;
$modelos = [
    $rutaApi.'/storage/app/modelos/face_detection_yunet_2023mar.onnx',
    $rutaApi.'/storage/app/modelos/face_recognition_sface_2021dec.onnx',
];

/* ---------- Acción: instalar ONNX Runtime desde NuGet ---------- */
$resultadoInstalacion = null;
if (($_POST['accion'] ?? '') === 'instalar-onnx' && hash_equals(CLAVE, (string) ($_POST['clave'] ?? ''))) {
    $resultadoInstalacion = instalarOnnx($plataforma, $rutaLib);
}

function instalarOnnx(?array $plataforma, ?string $destino): array
{
    if (! $plataforma || ! $destino) {
        return [false, 'Plataforma no soportada.'];
    }
    if (! ini_get('allow_url_fopen')) {
        return [false, 'allow_url_fopen está desactivado: el servidor no puede descargar archivos con PHP.'];
    }
    @set_time_limit(900);
    $temporal = tempnam(sys_get_temp_dir(), 'onnx').'.nupkg';
    try {
        $contexto = stream_context_create(['http' => ['follow_location' => 1, 'timeout' => 900, 'user_agent' => 'Kron (diagnostico)']]);
        $origen = @fopen(ONNX_URL_NUGET, 'rb', false, $contexto);
        if (! $origen) {
            return [false, 'No se pudo conectar a NuGet ('.(error_get_last()['message'] ?? 'sin detalle').').'];
        }
        $salida = fopen($temporal, 'wb');
        stream_copy_to_stream($origen, $salida);
        fclose($origen);
        fclose($salida);

        $hash = hash_file('sha256', $temporal);
        if (! hash_equals(ONNX_SHA256_NUGET, $hash)) {
            return [false, "El SHA-256 del paquete no coincide ({$hash}); no se instaló."];
        }
        if (! is_dir(dirname($destino)) && ! @mkdir(dirname($destino), 0775, true)) {
            return [false, 'No se pudo crear '.dirname($destino).' (¿RUTA_API correcta? ¿permisos?).'];
        }
        $entrada = class_exists('ZipArchive') ? 'zip://'.$temporal.'#'.$plataforma['nuget'] : 'phar://'.$temporal.'/'.$plataforma['nuget'];
        if (! @copy($entrada, $destino)) {
            return [false, 'No se pudo extraer la librería ('.(error_get_last()['message'] ?? 'sin detalle').').'];
        }

        return [true, 'ONNX Runtime '.ONNX_VERSION.' instalado en '.$destino];
    } finally {
        @unlink($temporal);
    }
}

/** FFI entrega un "const char*" como texto o como puntero según el caso. */
function texto($valor): string
{
    return is_string($valor) ? $valor : FFI::string($valor);
}

/* ---------- Revisiones ---------- */
$filas = [];
$agregar = function (string $grupo, string $nombre, ?bool $ok, string $detalle) use (&$filas) {
    $filas[] = compact('grupo', 'nombre', 'ok', 'detalle');
};

$agregar('PHP', 'Versión', version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION.' (se requiere 8.2 o superior)');
$agregar('PHP', 'Sistema', $plataforma !== null, PHP_OS_FAMILY.' '.$maquina.' · '.PHP_SAPI);
foreach (['ffi' => 'reconocimiento facial', 'gd' => 'fotos del rostro', 'pdo_mysql' => 'base de datos', 'mbstring' => 'Laravel', 'zip' => 'Excel', 'bcmath' => 'cálculos',
    'intl' => 'fechas y formatos', 'openssl' => 'cifrado', 'fileinfo' => 'archivos', 'opcache' => 'rendimiento (opcional)', 'redis' => 'colas y caché (opcional; si no, use la base de datos)'] as $ext => $para) {
    $opcional = in_array($ext, ['opcache', 'redis'], true);
    $hay = extension_loaded($ext);
    $agregar('Extensiones', $ext, $hay ? true : ($opcional ? null : false), ($hay ? 'activa' : 'no está activa').' · '.$para);
}

$ffiEnable = ini_get('ffi.enable');
$ffiWeb = in_array(strtolower((string) $ffiEnable), ['1', 'on', 'true'], true);
$agregar('Reconocimiento facial', 'ffi.enable', extension_loaded('ffi') ? $ffiWeb : false,
    var_export($ffiEnable, true).($ffiWeb ? '' : ' → debe ser "true" (con "preload" FFI sólo funciona en consola, no en la web)'));

$glibc = null;
$ffiError = null;
if (extension_loaded('ffi')) {
    try {
        if ($esWindows) {
            $c = FFI::cdef('int abs(int);', 'msvcrt.dll');
            $prueba = $c->abs(-7) === 7;
        } else {
            $c = FFI::cdef('const char *gnu_get_libc_version(void);', 'libc.so.6');
            $glibc = texto($c->gnu_get_libc_version());
            $prueba = true;
        }
        $agregar('Reconocimiento facial', 'FFI funciona en la web', $prueba, 'se llamó una función nativa del sistema');
    } catch (Throwable $e) {
        $ffiError = $e->getMessage();
        $agregar('Reconocimiento facial', 'FFI funciona en la web', false, $ffiError);
    }
}
if ($glibc !== null) {
    $agregar('Reconocimiento facial', 'glibc', version_compare($glibc, '2.28', '>=') ? true : null,
        $glibc.(version_compare($glibc, '2.28', '>=') ? '' : ' (antigua: ONNX Runtime podría no cargar; la prueba de abajo lo confirma)'));
}

$agregar('Reconocimiento facial', 'Carpeta de la API', is_file($rutaApi.'/artisan'), $rutaApi.(is_file($rutaApi.'/artisan') ? '' : ' → no se encontró artisan: ajuste RUTA_API'));
$libExiste = $rutaLib && is_file($rutaLib);
$agregar('Reconocimiento facial', 'Librería ONNX Runtime', $libExiste, $rutaLib ? ($libExiste ? $rutaLib : 'no está → use el botón "Instalar ONNX Runtime"') : 'plataforma no soportada');

if ($libExiste && extension_loaded('ffi') && $ffiError === null) {
    try {
        $ort = FFI::cdef('
            typedef struct OrtApiBase { const void* (*GetApi)(uint32_t version); const char* (*GetVersionString)(void); } OrtApiBase;
            const OrtApiBase* OrtGetApiBase(void);', $rutaLib);
        $base = $ort->OrtGetApiBase();
        $version = texto(($base->GetVersionString)());
        $agregar('Reconocimiento facial', 'ONNX Runtime carga', true, 'versión '.$version);
    } catch (Throwable $e) {
        $agregar('Reconocimiento facial', 'ONNX Runtime carga', false, $e->getMessage());
    }
}
foreach ($modelos as $m) {
    $agregar('Reconocimiento facial', 'Modelo '.basename($m), is_file($m), is_file($m) ? round(filesize($m) / 1048576, 1).' MB' : 'no está → súbalo a storage/app/modelos/');
}

$bytes = function (string $v): int {
    $n = (int) $v;

    return match (strtolower(substr(trim($v), -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
};
$memoria = ini_get('memory_limit');
$agregar('Límites', 'memory_limit', $memoria === '-1' || $bytes($memoria) >= 512 * 1048576 ? true : null, $memoria.' (recomendado 512M)');
$tiempo = (int) ini_get('max_execution_time');
$agregar('Límites', 'max_execution_time', $tiempo === 0 || $tiempo >= 120 ? true : null, $tiempo.' s (recomendado 120)');
$agregar('Límites', 'upload_max_filesize', $bytes(ini_get('upload_max_filesize')) >= 8 * 1048576 ? true : null, ini_get('upload_max_filesize').' (recomendado 8M)');
$agregar('Límites', 'post_max_size', $bytes(ini_get('post_max_size')) >= 32 * 1048576 ? true : null, ini_get('post_max_size').' (recomendado 32M)');
$agregar('Límites', 'allow_url_fopen', (bool) ini_get('allow_url_fopen'), ini_get('allow_url_fopen') ? 'activo' : 'desactivado (impide instalar ONNX Runtime desde aquí)');
$deshabilitadas = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
$agregar('Límites', 'Funciones deshabilitadas', null, $deshabilitadas ? implode(', ', $deshabilitadas) : 'ninguna');

$todoFacial = ! array_filter($filas, fn ($f) => $f['grupo'] === 'Reconocimiento facial' && $f['ok'] === false)
    && array_filter($filas, fn ($f) => $f['nombre'] === 'ONNX Runtime carga' && $f['ok'] === true);
$e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Diagnóstico de Kron</title>
<style>
  body { font-family: system-ui, sans-serif; margin: 0; background: #f2f2f0; color: #1e1e20; }
  main { max-width: 900px; margin: 0 auto; padding: 24px 16px 48px; }
  h1 { margin: 0 0 4px; } .sub { color: #6e6e73; margin: 0 0 20px; }
  .veredicto { padding: 16px 18px; border-radius: 12px; font-weight: 600; margin-bottom: 20px; }
  .bien { background: #e3f4ea; color: #157347; } .mal { background: #fdecea; color: #b42318; } .aviso { background: #fbf3cf; color: #7a5b00; }
  table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 12px; overflow: hidden; margin-bottom: 20px; }
  th { text-align: left; background: #1e1e20; color: #ecebe8; padding: 10px 12px; font-size: 14px; }
  td { padding: 9px 12px; border-top: 1px solid #e6e4e0; font-size: 14px; vertical-align: top; word-break: break-word; }
  td.e { width: 28px; text-align: center; font-weight: 700; } .ok { color: #157347; } .no { color: #b42318; } .nd { color: #7a5b00; }
  button { background: #f08a24; color: #1e1e20; border: 0; border-radius: 999px; padding: 12px 22px; font-weight: 700; font-size: 15px; cursor: pointer; }
</style>
</head>
<body><main>
<h1>Diagnóstico de Kron</h1>
<p class="sub"><?= $e(php_uname('n')) ?> · <?= $e(date('Y-m-d H:i')) ?> · Borre este archivo del servidor al terminar.</p>

<?php if ($resultadoInstalacion): ?>
  <div class="veredicto <?= $resultadoInstalacion[0] ? 'bien' : 'mal' ?>"><?= $e($resultadoInstalacion[1]) ?></div>
<?php endif ?>

<div class="veredicto <?= $todoFacial ? 'bien' : 'mal' ?>">
  <?= $todoFacial ? '✔ El reconocimiento facial puede funcionar en este servidor.' : '✘ El reconocimiento facial todavía no puede funcionar: revise las filas marcadas con ✘.' ?>
</div>

<?php foreach (array_unique(array_column($filas, 'grupo')) as $grupo): ?>
<table>
  <tr><th colspan="3"><?= $e($grupo) ?></th></tr>
  <?php foreach ($filas as $f): if ($f['grupo'] !== $grupo) continue; ?>
  <tr>
    <td class="e <?= $f['ok'] === true ? 'ok' : ($f['ok'] === false ? 'no' : 'nd') ?>"><?= $f['ok'] === true ? '✔' : ($f['ok'] === false ? '✘' : '!') ?></td>
    <td><?= $e($f['nombre']) ?></td>
    <td><?= $e($f['detalle']) ?></td>
  </tr>
  <?php endforeach ?>
</table>
<?php endforeach ?>

<?php if ($rutaLib && ! $libExiste): ?>
<form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Descargando (~160 MB), espere…'">
  <input type="hidden" name="clave" value="<?= $e($_GET['clave']) ?>">
  <input type="hidden" name="accion" value="instalar-onnx">
  <button>Instalar ONNX Runtime <?= $e(ONNX_VERSION) ?> desde NuGet</button>
</form>
<?php endif ?>
</main></body>
</html>
