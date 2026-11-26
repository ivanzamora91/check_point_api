# Kron — API

API REST (Laravel 12) del sistema de control de asistencia multiempresa. Plan completo: [docs/PLAN_DESARROLLO.md](docs/PLAN_DESARROLLO.md).

## Requisitos
- PHP 8.2+ (`pdo_mysql`, `mbstring`, `intl`; `gd` y `ffi` para el módulo facial)
- Composer 2
- MySQL 8 / MariaDB 10.4+

## Instalación local
```bash
composer install
cp .env.example .env
php artisan key:generate
```
Configurar en `.env` la base de datos y `ADMIN_SISTEMA_CORREO`, `ADMIN_SISTEMA_CONTRASENA`, `DEMO_CONTRASENA`. Crear las bases `check_point` y `check_point_pruebas` (utf8mb4).

```bash
php artisan migrate --seed                 # permisos, roles plantilla y administrador del sistema
php artisan db:seed --class=DemoSeeder     # opcional: grupo demo con 2 empresas y usuarios de prueba
php artisan serve
php artisan test
```

Usuarios de `DemoSeeder` (contraseña = `DEMO_CONTRASENA`): `cuenta@demo.test` (administrador de cuenta), `rh@demo.test` (RH en empresa DEMN), código de acceso `DEMN0001` (empleado).

## Convenciones
- **Tablas en plural y campos en singular, en español**, sin ñ ni acentos. Una prueba (`ConvencionNombresTest`) falla si aparece una tabla en singular o columnas como `created_at`, `name`, `email`.
- Los modelos extienden `App\Models\ModeloBase` (marcas `fecha_creacion` / `fecha_actualizacion`), declaran `$table` y usan `EliminacionLogica` para `fecha_eliminacion`.
- En migraciones usar `$table->marcasTiempo()` y `$table->eliminacionLogica()`.
- Única excepción: tablas internas del framework (`migrations`, `cache`, `jobs`, `personal_access_tokens`, …).

## Autenticación y permisos
- Sanctum con tokens. `POST /api/v1/autenticacion/inicio-sesion` acepta `usuario` (correo o código de acceso) y `contrasena`.
- Tipos de usuario: `sistema`, `cuenta` (acceso total a su cuenta), `operativo` y `empleado` (permisos por roles asignados por empresa).
- Permisos en `App\Support\CatalogoPermisos`; se sincronizan con `PermisosSeeder`. En rutas: `->middleware('can:empleados.crear,empresa')`; en código: `$usuario->can('empleados.crear', $empresa)`.
- Middlewares: `cuenta.vigente` (423 si la cuenta está suspendida), `contrasena.vigente` (403 si debe cambiar contraseña), `acceso.empresa` (404 si la empresa está fuera de su ámbito).

## Cola de trabajos
La generación masiva de credenciales corre en la cola. En desarrollo hay que dejar un worker abierto:
```bash
php artisan queue:work --tries=1 --timeout=1800
```
En producción: Redis + Horizon (o `queue:work` bajo supervisor).

## Suscripciones y tareas programadas
- El cobro vive fuera del sistema: el administrador del sistema registra renovaciones en `/api/v1/sistema/cuentas/{cuenta}/suscripciones`.
- `php artisan cuentas:revisar-vencimientos` calcula el estatus de cada cuenta (activa → en gracia → suspendida) y envía los recordatorios. Corre diario a las 00:10 (hora de `CHECKPOINT_ZONA_HORARIA`); en el servidor se necesita el cron `* * * * * php artisan schedule:run`.
- Días de gracia por omisión: `SUSCRIPCION_DIAS_GRACIA` (15).
- `php artisan credenciales:purgar` (cada hora) borra las contraseñas de los lotes de credenciales con más de 48 horas.

## Políticas de checada y turnos
- **Políticas** (`App\Servicios\ServicioPoliticas`, `ResolvedorPoliticaAsistencia`): la de empresa define todo; departamento, puesto y empleado sólo lo que cambian (`null` = heredar). Prioridad empleado → puesto → departamento → empresa, salvo `requiere_prueba_vida` (gana el "sí") y `precision_maxima_metro` (gana el menor). Cada cambio es una versión con `fecha_inicio_vigencia` ≥ hoy; las checadas guardarán el id de la versión aplicada.
- **Calendario** (`ServicioCalendarioTurno`): excepción del empleado → excepción de la empresa → festivo obligatorio → turno fijo o rotación. Las jornadas nocturnas pertenecen al día en que empiezan. `POST /empresas/{id}/festivos/oficiales` carga los días de descanso obligatorio de la LFT.

## Checadas
- `ServicioEventoAsistencia`: el empleado checa en `POST /api/v1/mi/checadas` con `clave_idempotencia` (UUID generado en el teléfono) y sincroniza lo guardado sin conexión en `POST /api/v1/mi/checadas/sincronizacion`. Repetir una clave devuelve la misma checada.
- En línea manda la hora del servidor y lo que no cumple la política responde 422 sin guardarse. Fuera de línea manda la hora del teléfono y lo que no cumple queda `pendiente_revision` para Recursos Humanos.
- Correcciones: nunca se borra una checada; se anula y, si hace falta, se captura otra manual ligada con `evento_origen_id`.

## Motor de cálculo
- `ServicioCalculoAsistencia` genera `jornadas` (una vigente por empleado y día; los recálculos que cambian algo guardan la anterior), `intervalos_jornadas` e `incidencias`.
- Se recalcula solo al registrar, revisar, anular o corregir checadas y al autorizar o cancelar permisos. `php artisan asistencia:calcular [--fecha=AAAA-MM-DD] [--empresa=id]` cierra el día anterior (programado a las 01:30). Los recálculos grandes pedidos desde el web van a la cola (`CalcularAsistencia`).
- Tiempo extra (`ServicioTiempoExtra`): calcular (motor) → solicitar (`tiempo_extra.solicitar`) → autorizar (`tiempo_extra.autorizar`, nunca quien lo solicitó ni el propio empleado). Lo autorizado se copia a cada versión nueva de la jornada, topado al extra recalculado.
- Comida: manda la política de checada; las pausas no pagadas del turno se descuentan como descansos adicionales (no registre la comida en ambos lados).

## Documentos
- `docs/PLAN_DESARROLLO.md`: plan y avance por fase.
- `docs/DESPLIEGUE.md`: servidores, variables, procesos, respaldos y builds móviles.
- `docs/CRITERIOS_ACEPTACION.md`: criterios y la prueba que los respalda.
- `docs/PILOTO.md`: cómo llevar el piloto con el primer cliente.
- Prueba de carga (no corre por omisión): `php artisan test --group=carga`.

## Reportes y tableros
- `app/Reportes`: un reporte = columnas + filas ya formateadas (`ContextoReporte` lleva empresas, empleados visibles con ámbito, periodo y filtros). `ServicioReportes` los ejecuta para la vista JSON, Excel (`App\Exports\ReporteExcel`) y PDF (`resources/views/pdf/reporte.blade.php`).
- Rutas: `GET empresas/{id}/reportes[/{clave}[/{excel|pdf}]]` y el consolidado `GET cuenta/reportes/...`; tableros en `GET empresas/{id}/tablero` y `GET cuenta/tablero` (`ServicioTableros`).
- Agregar un reporte: crear la clase en `app/Reportes` y registrarla en `ServicioReportes::REPORTES`.

## Reconocimiento facial (sin Python ni nube)
Modelos ONNX de OpenCV Zoo (YuNet para detectar, SFace para reconocer) ejecutados dentro de PHP con `ankane/onnxruntime` vía FFI. Código en `app/Servicios/Facial`.

```bash
php artisan facial:descargar-modelos                                   # ~38 MB, verifica SHA-256
php -d extension=ffi artisan facial:comparar foto1.jpg foto2.jpg       # ¿misma persona?
php -d extension=ffi artisan facial:evaluar carpeta/                   # carpeta/<persona>/*.jpg → precisión y tiempos
php -d extension=ffi vendor/bin/pest                                   # incluye las pruebas faciales
```
- No hace falta editar `php.ini`: en CLI basta `-d extension=ffi`. En el servidor (FPM/Octane) se habilita `extension=ffi` y `ffi.enable=true`.
- `composer install` instala la librería nativa de ONNX Runtime desde el paquete oficial de Microsoft en NuGet (`Microsoft.ML.OnnxRuntime`, con verificación SHA-256), porque las releases de GitHub de `microsoft/onnxruntime` ya no están disponibles. Si falla, el resto del sistema funciona pero el reconocimiento facial no: reintentar con `php artisan facial:instalar-onnxruntime` (`--forzar` para reinstalar). Al actualizar `ankane/onnxruntime` hay que agregar el SHA-256 del nuevo `.nupkg` en `App\Support\InstaladorOnnxRuntime::SHA256_NUGET`.
- Umbral de coincidencia en `FACIAL_UMBRAL_COINCIDENCIA` (0.363 por defecto); se calibra con `facial:evaluar` y fotos reales.
- Servidor de desarrollo: `.claude/launch.json` arranca la API con `PHP_INI_SCAN_DIR` apuntando a `.claude/php/ffi.ini` (FFI sólo para este proyecto, sin tocar el `php.ini` de XAMPP).
- `ServicioReconocimientoFacial`: registro (con consentimiento; plantillas cifradas con `FACIAL_LLAVE` o `APP_KEY`), verificación 1:1 (app), identificación 1:N (kiosco, `FACIAL_MARGEN_IDENTIFICACION`) y prueba de vida por giro de cabeza (`FACIAL_GIRO_MINIMO`). No se guardan imágenes.
- Kiosco: el dispositivo se vincula en `/kiosco` del web con un código de un solo uso (Configuración → Kioscos) y usa su propia credencial (`POST /api/v1/kiosco/checadas`, middleware `kiosco`).
- Pruebas sin FFI: `tests/Support/ProveedorFacialFalso.php` sustituye el motor (el tamaño de la imagen indica persona y giro).

## Formato de errores
```json
{ "codigo": "CREDENCIALES_INVALIDAS", "mensaje": "Usuario o contraseña incorrectos." }
```
Validación: `codigo = VALIDACION` y `errores` por campo.
