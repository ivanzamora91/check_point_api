# Despliegue de Kron

Tres piezas: **API** (Laravel, este repositorio), **web** (Next.js, `../check_point_web`) y **app móvil** (Expo, `../check_point_movil`). La web y el kiosco hablan con la API desde el servidor de Next (BFF); la app móvil, directo con la API.

```
Teléfonos ──HTTPS──► api.<dominio>  (nginx → PHP-FPM u Octane) ──► MariaDB/MySQL
Navegador ─HTTPS──► app.<dominio>  (nginx → Next.js) ──► api.<dominio>     └─► Redis (colas, caché)
Tableta kiosco ──► app.<dominio>/kiosco
```

## 1. Servidor de la API

**¿Hosting con cPanel u otro sin consola?** Antes de montar nada, suba `herramientas/diagnostico-servidor.php` a `public_html` (cambie `CLAVE` y `RUTA_API` dentro del archivo), ábralo con `?clave=...` y bórrelo al terminar: dice si FFI funciona en la web, si ONNX Runtime carga (y puede instalarlo desde NuGet con un botón) y qué límites o extensiones faltan.

**Requisitos**: VPS o servidor propio (los hostings compartidos desactivan FFI). PHP 8.2+ con `ffi`, `gd`, `pdo_mysql`, `mbstring`, `zip`, `bcmath`, `intl`, `opcache`; MariaDB 10.6+ o MySQL 8; Redis; nginx; supervisor.

`php.ini` de producción:

```ini
extension=ffi
ffi.enable=true            ; el motor facial (ONNX Runtime) se carga por FFI
memory_limit=512M
max_execution_time=120     ; exportaciones grandes (≈25 s por 14,000 filas)
upload_max_filesize=8M     ; cada foto del rostro ≤ 4 MB
post_max_size=32M          ; hasta 5 fotos por registro facial
opcache.enable=1
```

**Recomendado: Laravel Octane (FrankenPHP)**. Sin Octane, cada verificación facial vuelve a cargar los modelos (~1 s). Con Octane quedan en memoria.

### Pasos (primera vez y en cada versión)

```bash
composer install --no-dev --optimize-autoloader   # instala también ONNX Runtime desde NuGet (verifica SHA-256)
php artisan facial:instalar-onnxruntime           # sólo si composer avisó que ONNX Runtime no se instaló
php artisan facial:descargar-modelos              # modelos YuNet + SFace (~38 MB), una sola vez
php artisan migrate --force
php artisan db:seed --class=PermisosSeeder --force # sincroniza permisos y roles plantilla (en cada versión)
php artisan optimize                               # config, rutas, eventos y vistas en caché
php artisan queue:restart                          # los workers toman el código nuevo
```

Sólo la primera vez: `php artisan key:generate` y crear al administrador del sistema definiendo `ADMIN_SISTEMA_CORREO` / `ADMIN_SISTEMA_CONTRASENA` y ejecutando `php artisan db:seed --force` (crea permisos, roles y ese usuario). Después, quite la contraseña del `.env`. **No ejecute `DemoSeeder` en producción.**

### Variables de entorno (producción)

| Variable | Valor |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` (con `true` se exponen trazas y configuración) |
| `APP_KEY` | generada una vez; **respaldar** |
| `FACIAL_LLAVE` | `base64:` + 32 bytes aleatorios (`php -r "echo 'base64:'.base64_encode(random_bytes(32));"`); **respaldar** |
| `DB_*` | base dedicada, usuario sin privilegios de administración |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `redis` |
| `SANCTUM_EXPIRACION_MINUTOS` | 43200 (30 días) o menos |
| `PROXIES_CONFIABLES` | IP del nginx y del servidor de Next |
| `CHECKPOINT_ZONA_HORARIA` | `America/Mexico_City` (horario de tareas programadas) |
| `MAIL_*` | avisos de vacaciones y de vencimiento de suscripción. Lumbyte: `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtps`, `MAIL_HOST=kron.lumbyte.com.mx`, `MAIL_PORT=465`, `MAIL_USERNAME`/`MAIL_FROM_ADDRESS=no-reply@kron.lumbyte.com.mx`, `MAIL_PASSWORD` (la de la cuenta). Los correos salen por la cola: requiere el worker |
| `KRON_PORTAL_URL` | dirección del portal web, para los botones de los correos |
| `FACIAL_UMBRAL_COINCIDENCIA` | calibrado con fotos reales (ver `facial:evaluar`) |

> Si se pierden `APP_KEY` o `FACIAL_LLAVE`, las plantillas faciales cifradas ya no se pueden leer y cada empleado tendría que volver a registrar su rostro. Guárdelas fuera del servidor (gestor de secretos).

### Procesos permanentes

`/etc/supervisor/conf.d/checkpoint.conf`:

```ini
[program:checkpoint-cola]
command=php /srv/check_point_api/artisan queue:work redis --tries=1 --timeout=1800 --max-time=3600
numprocs=2
autorestart=true
user=www-data
stopwaitsecs=1800
redirect_stderr=true
stdout_logfile=/var/log/checkpoint/cola.log
```

Cron (tareas programadas: vencimientos 00:10, cierre de asistencia 01:30, purga de credenciales y tokens):

```
* * * * * www-data php /srv/check_point_api/artisan schedule:run >> /dev/null 2>&1
```

### Respaldos

- Base de datos: diario completo + binlog; conservar 30 días; probar la restauración cada mes.
- `.env` (o el gestor de secretos) con `APP_KEY` y `FACIAL_LLAVE`.
- `storage/app` no guarda fotos de rostros (sólo plantillas en la base); sí los modelos ONNX, que se pueden volver a descargar.

## 2. Web (Next.js)

```bash
npm ci
npm run build
npm run start -- --port 3000   # detrás de nginx con HTTPS; bajo pm2 o systemd
```

Variable: `CHECKPOINT_API_URL=https://api.<dominio>` (sin `/api/v1`). La cookie de sesión es `httpOnly` y `secure` en producción, así que el sitio debe servirse por HTTPS. **El kiosco necesita HTTPS** para que el navegador permita la cámara.

## 3. App móvil (EAS)

```bash
npm i -g eas-cli && eas login
eas init                                   # liga el proyecto a la cuenta de Expo
eas env:create --environment production --name EXPO_PUBLIC_API_URL --value https://api.<dominio>
eas env:create --environment preview    --name EXPO_PUBLIC_API_URL --value https://api-pruebas.<dominio>
eas build --profile preview --platform android    # APK para el piloto (instalación directa)
eas build --profile production --platform all     # versiones para tiendas (número de build automático)
eas submit --profile production --platform all    # requiere cuentas de Google Play y Apple Developer
```

Identificador: `com.lumbyte.kron`. Permisos que pide: ubicación sólo en uso (no en segundo plano) y cámara (no micrófono); los textos están en `app.json`. Para la ficha de la tienda: aviso de privacidad público y explicación del uso de ubicación y del reconocimiento facial.

## 4. Verificación después de desplegar

1. `GET https://api.<dominio>/up` responde 200.
2. Iniciar sesión en la web como administrador del sistema y abrir una cuenta.
3. `php artisan schedule:list` muestra las tareas; `supervisorctl status` muestra la cola corriendo.
4. Desde un teléfono con la app de *preview*: iniciar sesión con un código de empleado y registrar una checada.
5. Vincular un kiosco de prueba y checar con un rostro registrado.
6. Revisar `storage/logs/laravel.log` sin errores.

## 5. Capacidad medida

Prueba de carga incluida (`php artisan test --group=carga`, 500 empleados, un mes de checadas, en una PC de desarrollo con XAMPP):

| Proceso | Tiempo |
|---|---|
| Cierre nocturno de un día | 13–19 s |
| Recálculo de un mes (14,000 jornadas; va a la cola) | ≈ 140 s |
| Reporte concentrado del mes | 0.3 s |
| Asistencia diaria del mes a Excel (14,000 filas) | ≈ 24 s |
| Tablero | 0.15 s |
| Identificación en kiosco contra 500 rostros | 0.2 s (más el análisis de la foto) |

Para empresas de miles de empleados: más workers de cola, Octane y, si las exportaciones se vuelven lentas, generarlas en la cola.
