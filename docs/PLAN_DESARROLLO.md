# Kron — Plan de desarrollo

> Sistema multiempresa de control de asistencia, rentado por suscripción anual.
> Base: documento "contexto general" + requisitos adicionales (cuentas/grupos, suscripción, doble nivel de administración, número de empleado único por empresa, credenciales masivas y estatus alta/baja).

| Proyecto | Ruta | Tecnología |
|---|---|---|
| API | `ProyectoIBS/check_point_api` | Laravel 12, PHP 8.2+, MySQL 8 / MariaDB 10.4+, Redis (colas/caché) |
| Móvil | `ProyectoIBS/check_point_movil` | React Native + Expo SDK 57 (Android / iOS), Expo Router |
| Web | `ProyectoIBS/check_point_web` | Next.js 16 (App Router, Cache Components) + TypeScript + Tailwind 4 |

## Avance

| Fase | Estado |
|---|---|
| 0. Fundaciones | Completa salvo calibración facial con fotos reales. API (convenciones, Sanctum, RBAC por empresa, auditoría, errores en español), web (login BFF, cambio de contraseña, panel), móvil (login, cambio de contraseña, inicio), CI en los 3 repos y motor facial en PHP funcionando (YuNet + SFace vía ONNX Runtime; con imágenes de muestra: 0 errores en 45 comparaciones, ~250–450 ms por foto en CLI sin Octane) |
| 1. Plataforma SaaS | Completa. API: planes, alta de cuentas con administrador y suscripción, renovaciones (sin huecos dentro de la gracia; desde hoy si ya estaba suspendida; sin traslapes), suspensión/cancelación/reactivación manual, cálculo automático activa → en gracia → suspendida con cierre de sesiones, recordatorios 30/15/7/1 días + gracia + suspensión (una sola vez cada uno), empresas con límite del plan y clave inmutable, tablero. Web: tablero, cuentas (listado, alta, detalle con renovación y estatus), planes, suscripción y empresas del administrador de cuenta. 32 pruebas de API |
| 2. Organización y empleados | Completa. API: divisiones, departamentos y puestos (únicos por empresa, se desactivan en vez de borrarse); empleados con número único por empresa (incluidas bajas, inmutable), alta/baja/reingreso con movimientos, asignaciones con historial, límite de empleados del plan en todo el grupo (con bloqueo contra altas simultáneas); importación Excel/CSV todo-o-nada con revisión previa, errores por fila, duplicados en archivo y BD, catálogos por nombre o clave y creación opcional; plantilla .xlsx con celdas de texto; usuarios administrativos con roles por empresa y ámbito por división/departamento; roles propios. Web: organización, empleados (listado con filtros, alta, expediente con historial, baja/reingreso, cambio de asignación), importación en dos pasos, usuarios y roles. 50 pruebas de API |
| 3. Credenciales y login móvil | Completa. Código `CLAVE-NÚMERO` y contraseña "palabra + 4 dígitos" por empleado; lotes en cola (sin acceso / departamento / todos), respetando bajas y ámbito; PDF de tarjetas para recortar y Excel, disponibles 48 h con las contraseñas cifradas y purgadas al vencer; restablecimiento individual desde el expediente; regenerar cierra sesiones; cambio obligatorio opcional. Organización con catálogos que no se eliminan si los usa un empleado. Web: pantallas de credenciales y lote con actualización automática. Móvil: login por código y datos del empleado. 61 pruebas de API |
| 4. Políticas, turnos y calendario | Completa. API: política base de la empresa (se crea con la empresa) y excepciones por departamento, puesto o empleado que heredan campo por campo; versiones con fecha de inicio (nunca hacia atrás, corrección en el mismo día sin versión nueva); la prueba de vida y la precisión GPS más estrictas siempre ganan; ubicaciones con radio (Haversine); política efectiva por empleado y fecha con el origen de cada regla. Turnos con horario por día, nocturnos (pertenecen al día en que empiezan), pausas pagadas/no pagadas y tolerancias; rotaciones por semana (cambian en lunes) o por día (12×36); asignación individual y masiva con historial; festivos (carga de los oficiales LFT art. 74, incluido el 1 de octubre sexenal) y excepciones de empresa o empleado con prioridad excepción empleado → excepción empresa → festivo → turno. Web: menú Configuración (políticas con historial y cambios programados, ubicaciones con mapa OpenStreetMap embebido, turnos, rotaciones, calendario) y en el expediente: próximos 14 días, turnos, política efectiva, cambio de turno y excepciones. 77 pruebas de API |
| 5. Checadas (botón + GPS) | Completa. API: `eventos_asistencia` con clave de idempotencia (UUID del teléfono; reintentos y reenvíos no duplican), validación contra la política efectiva del día (método, precisión GPS, geocerca con la ubicación más cercana y su distancia) y secuencia entrada → comida → salida (la comida sólo si la política la registra por checada; las jornadas nocturnas se siguen hasta 18 h). En línea, lo que no cumple se rechaza al momento con el motivo y no se guarda; fuera de línea se guarda siempre con la hora del teléfono y queda en revisión si no cumple, si la política no permite checar sin conexión, si el reloj viene adelantado o si llega más de 72 h tarde. Revisión (aceptar/rechazar con comentario), anulación y captura manual que puede reemplazar una checada (la original queda anulada y ligada), todo por ámbito. Móvil: inicio con la jornada y el botón de lo que sigue, GPS sólo al checar, cola local en SQLite que se envía al volver la señal o al abrir la app, aviso antes de cerrar sesión con checadas sin enviar, historial de 14 días. Web: pantalla Checadas con filtros, aviso de pendientes, revisión, anulación y corrección; en el expediente, checadas de 7 días y captura manual. 87 pruebas de API |
| 6. Motor de cálculo | Completa. API: las checadas aceptadas se agrupan en sesiones (entrada → comidas → salida) y cada sesión se asigna al día cuya entrada programada está más cerca (los turnos nocturnos quedan en el día en que empiezan). Por día: programado, real, tiempo bruto, pausas, neto, retardo (después de la tolerancia), salida anticipada, extra calculado (desde el mínimo del turno; todo lo trabajado en descanso o festivo) y estatus (completa, incompleta, en curso, en revisión, falta, descanso, festivo, permiso, sin turno). Comida según la política (medida, fija o sin descuento) y pausas no pagadas del turno como descansos adicionales. Falta sólo si el día laboral ya terminó, sin permiso autorizado ni checadas en revisión. Incidencias: falta, retardo, salida anticipada, checada faltante, comida excedida o no registrada, trabajo en descanso o festivo. Recálculo con historial: si el resultado cambia, la versión anterior queda guardada; si no, no se crea otra. Las incidencias que atendió una persona se conservan y las que ya no aplican se descartan solas. Se recalcula al momento con cada checada, revisión, corrección o permiso; cada noche (01:30) se cierra el día anterior (`asistencia:calcular`); a petición por rango, en la cola si es grande. Permisos laborales con tipos por empresa (vacaciones, incapacidad, con y sin goce), sin traslapes; RH los registra autorizados y el empleado los solicita (`mi/permisos`). Web: menú Asistencia con Jornadas (resumen por estatus, recálculo y últimas corridas), detalle del día con tramos, incidencias y versiones, Incidencias (justificar, resolver, descartar, reabrir) y Permisos (autorizar, rechazar, cancelar, tipos); en el expediente, asistencia de dos semanas, permisos y registro de permiso. 96 pruebas de API |
| 7. Horas extra | Completa. **Cambio 05/11/2026: autorización directa.** El extra sale de las checadas y quien tiene `tiempo_extra.autorizar` lo decide en su bandeja (`GET tiempo-extra/por-autorizar`, `POST tiempo-extra/autorizacion`: un día total, parcial o rechazado, o varios a la vez aprobando todo lo calculado o rechazando), sin que nadie lo pida y sin plazo; la "solicitud" del empleado o su supervisor queda como **justificación** opcional que el autorizador ve junto al día (también después de un rechazo). Cada decisión queda en `solicitudes_tiempo_extra` (directa: el autorizador como solicitante, `es_directa`). Diseño original: el motor calcula el extra, el empleado (móvil) o su supervisor (web) lo solicita —hasta lo calculado, dentro de 30 días y una solicitud activa por día— y otra persona con `tiempo_extra.autorizar` lo autoriza total, parcialmente (con minutos y comentario) o lo rechaza. Nadie autoriza su propio extra ni lo que él mismo solicitó (salvo el administrador de la cuenta). Lo autorizado queda en `jornadas.minuto_extra_autorizado`; si un recálculo baja el extra, lo autorizado se ajusta al nuevo cálculo. El solicitante puede retirar una solicitud pendiente. Permiso nuevo `tiempo_extra.solicitar` (supervisor, recursos humanos y empleado). Web: Asistencia → Tiempo extra (pendientes por autorizar, historial y días con extra sin solicitar); Jornadas muestran lo autorizado. Móvil: pantalla Mi tiempo extra. 101 pruebas de API |
| 8. Reconocimiento facial y kiosco | Completa salvo calibración con fotos reales y Octane. API: registro del rostro por Recursos Humanos (3 a 5 fotos de la misma persona, aceptación del aviso de privacidad con versión y fecha, rechazo si el rostro ya está registrado para otro empleado); sólo se guardan plantillas cifradas con llave dedicada (`FACIAL_LLAVE`) y se borran al revocar; verificación 1:1 en la app (métodos facial y facial + GPS, siempre en línea) e identificación 1:N en kioscos (umbral y margen sobre el segundo candidato); prueba de vida por reto: entre 3 capturas la cabeza debe girar (posición de la nariz respecto a los ojos; una foto impresa no cambia esa proporción), exigida según la política; cada intento queda en `verificaciones_faciales` (sin imágenes) y la checada se liga a su verificación. Kioscos: alta con código de vinculación de un solo uso (24 h), credencial de dispositivo propia, ubicación fija, desactivación inmediata; botón Comida que resuelve salida o regreso. Web: Configuración → Kioscos, tarjeta Reconocimiento facial en el expediente (cámara del navegador o fotos, consentimiento, revocación, últimos intentos) y la pantalla de kiosco (`/kiosco`, cámara, reloj y reto). Móvil: checada con rostro (cámara frontal, 1 o 3 fotos). 106 pruebas de API + 4 del motor real con FFI |
| 9. Reportes y tableros | Completa. Los 9 reportes del contexto (asistencia diaria, concentrado, retardos, faltas y ausencias, jornadas incompletas, tiempo extra, incidencias, auditoría y registros de checada) en `app/Reportes`, con filtros de periodo (hasta un año), división, departamento, puesto, empleado, turno y tipo/estado de incidencia, siempre dentro del ámbito del usuario (auditoría exige `auditoria.ver`). La misma salida se ve en pantalla (hasta 1,000 filas), en Excel (hasta 50,000, horas como texto) y en PDF (hasta 3,000, horizontal si hay muchas columnas). Consolidado de la cuenta: los mismos reportes con columna Empresa, filtrables por empresa. Tableros: por empresa (hoy en tiempo real desde las checadas, cierre de ayer, pendientes por atender con enlaces, tendencia de 14 días y retardos más frecuentes) y del grupo en el inicio del administrador de cuenta (totales y una fila por empresa). Web: menú Tablero y Reportes (de la empresa y del grupo); descargas a través del servidor web. 113 pruebas de API |
| 10. Estabilización y salida | Parte técnica completa; faltan el piloto, la calibración facial con fotos reales y la publicación en tiendas (requieren al cliente y las cuentas de Apple/Google). Seguridad: tokens con vencimiento (30 días) y purga diaria, encabezados de seguridad en API y web, pruebas de aislamiento que recorren todas las rutas de empresa con un usuario de otra cuenta, rutas cruzadas entre empresas, ámbito, empleado y kiosco con cuenta suspendida; sin vulnerabilidades conocidas en dependencias de API y web (las del móvil son de herramientas de compilación de Expo). Carga: prueba con 500 empleados y un mes de checadas (`--group=carga`); se optimizó el motor (la política se resuelve una vez por corrida: recálculo del mes de 269 s a 140 s) y los reportes grandes (cursor en vez de paginación: 31 s → 24 s en 14,000 filas a Excel). Salida: build de producción del web, cachés de la API, perfiles de EAS (`eas.json`) con permisos mínimos, y documentos `DESPLIEGUE.md`, `CRITERIOS_ACEPTACION.md` y `PILOTO.md`. 120 pruebas de API |
| 11. Mejoras posteriores (octubre 2026) | Completa. **Identidad Kron**: carbón y naranja, símbolo de cronómetro con K, ilustración de acceso, tema claro/oscuro con selector (web), esqueletos de carga y catálogos con altas y ediciones en ventanas modales; la app y los PDF con la misma marca. **Modo soporte** del administrador del sistema (ver sección 4): sólo lectura, ligado al token de la sesión, cada consulta en `accesos_soporte` y nada en la bitácora del cliente; se puede volver a entrar mientras siga vigente. **Kiosco automático**: el navegador detecta movimiento y la API sólo ubica el rostro (`kiosco/deteccion`, ~90 ms) antes de la checada completa; la misma persona no vuelve a checar en 2 minutos (`CHECADA_RECIENTE`). **Portal web del empleado**: inicio con su jornada y checada desde el navegador con todos los métodos que su política permite (botón, GPS, facial, facial + GPS; las checadas quedan con origen `web`), Mis checadas, Tiempo extra y Permisos. **Móvil**: barra inferior (Inicio, Historial, Extra, Permisos, Perfil), checadas en línea de tiempo y solicitud de permisos con fechas por día. El empleado puede retirar su permiso mientras nadie lo revisa (`mi/permisos/{id}/cancelacion`). 133 pruebas de API |
| 12. Integración con Microsip Nómina | Diseño listo (sección 13); falta probar la escritura en una copia de la base de Microsip antes de construir |

---

## 1. Arquitectura general

```
 App móvil (Expo) ─┐
 Web Next.js ──────┼──HTTPS──► API Laravel /api/v1 ──► MySQL
 Kiosco (modo web) ┘                 │          └──► Redis (colas, caché, rate-limit)
                                     └──► Módulo facial interno (ONNX Runtime vía PHP FFI, dentro de Laravel)
```

- **API única** versionada en `/api/v1`, separada en grupos de rutas:
  - `/api/v1/sistema/*` — administrador del sistema (plataforma).
  - `/api/v1/cuenta/*` — administrador de la cuenta contratante (quien paga).
  - `/api/v1/empresas/{empresa}/*` — administración operativa de cada empresa.
  - `/api/v1/movil/*` — operaciones del empleado (checar, historial, solicitudes).
  - `/api/v1/kiosco/*` — autenticado por token de dispositivo, no por usuario.
- **Autenticación**: Laravel Sanctum con tokens personales.
  - Móvil: token guardado en `expo-secure-store`.
  - Web: Next.js hace el login del lado servidor y guarda el token en una cookie `httpOnly` (patrón BFF); el navegador nunca ve el token.
  - Kiosco: token de dispositivo emitido al dar de alta el kiosco (hash en BD, revocable).
- **Toda autorización se valida en el backend** (Policies + middleware de ámbito). Ocultar opciones en la UI es sólo cosmético.
- **Multi-tenant por columna**: cada tabla operativa lleva `empresa_id`; la empresa pertenece a una `cuenta`. Un *global scope* de Eloquent filtra por las empresas a las que el usuario tiene acceso.

---

## 2. Convenciones de nomenclatura (obligatorias)

### Base de datos
- **Tablas en plural, en español, snake_case**: `empresas`, `empleados`, `divisiones`, `asignaciones_laborales`, `eventos_asistencia`.
- **Campos en singular, en español, snake_case**: `nombre`, `numero_empleado`, `estatus`, `fecha_alta`, `duracion_minuto`, `limite_empleado`.
- **Sin ñ ni acentos** en identificadores: `contrasena`, `anio`, `ubicacion`.
- **Llaves foráneas**: `{tabla_en_singular}_id` → `empresa_id`, `departamento_id`, `version_politica_id`.
- **Tablas pivote**: ambos términos en plural → `roles_permisos`, `usuarios_roles`, `usuarios_empresas`.
- **Booleanos**: prefijo `es_`, `requiere_`, `permite_` o el adjetivo `activo`.
- **Catálogos cerrados**: columnas `string`/`enum` con valores en español en minúsculas (`alta`, `baja`, `pendiente_revision`).
- **Marcas de tiempo**: `fecha_creacion`, `fecha_actualizacion`, `fecha_eliminacion` (soft delete).

### Cómo se cumple en Laravel
Laravel infiere nombres en inglés (`Division` → `divisions`), así que **cada modelo declara su tabla** y se usa un modelo base:

```php
abstract class ModeloBase extends Model
{
    const CREATED_AT = 'fecha_creacion';
    const UPDATED_AT = 'fecha_actualizacion';
}

class Division extends ModeloBase
{
    use SoftDeletes;
    const DELETED_AT = 'fecha_eliminacion';
    protected $table = 'divisiones';
}

class Usuario extends Authenticatable
{
    protected $table = 'usuarios';
    protected $authPasswordName = 'contrasena';
    protected $rememberTokenName = 'token_recordar';
}
```

- En migraciones **no** usar `$table->timestamps()` ni `softDeletes()`; se usa un macro `$table->marcasTiempo()` / `$table->eliminacionLogica()` registrado en un ServiceProvider.
- `config/auth.php`: provider apuntando a `App\Models\Usuario`.
- **Excepción documentada**: las tablas internas del framework conservan su nombre (`migrations`, `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks`, `personal_access_tokens`). Renombrar sus columnas rompe Sanctum/colas y no aporta al dominio.
- **No usar `spatie/laravel-permission`**: sus columnas (`name`, `guard_name`) son fijas en inglés. Se implementa RBAC propio (sección 5), que además necesita ámbito por empresa/departamento.
- Clases de dominio (modelos, servicios, requests) también en español para que coincidan con la BD: `Empleado`, `ServicioEventoAsistencia`, `ResolvedorPoliticaAsistencia`.

---

## 3. Modelo comercial: cuentas, empresas y suscripción

### Jerarquía
```
Cuenta (cliente contratante / grupo)  ── 1 suscripción vigente ── Plan
 └── Empresa 1..N  (p. ej. un grupo con 4 razones sociales)
      └── Divisiones / Departamentos / Puestos / Empleados …
```

- Una **cuenta** es quien firma y paga. Puede ser una sola empresa o un grupo con varias.
- El **plan** define límites: número de empresas, número de empleados en alta, funciones (reconocimiento facial, kiosco).
- La **suscripción es anual**. Si no se renueva, **se desactiva la cuenta completa** (todas sus empresas).

> **Fuera de alcance**: cobranza, precios, pagos, pasarela y facturación se manejan en otro proceso. Kron sólo controla la **vigencia**: el administrador del sistema registra la renovación (nueva fecha de vencimiento) cuando cobranza la confirma.

### Ciclo de vida de la cuenta
| Estatus | Cuándo | Efecto |
|---|---|---|
| `activa` | Suscripción vigente | Operación normal |
| `en_gracia` | Venció y no se ha renovado; dentro de `dias_gracia` (configurable, p. ej. 15) | Todo funciona; aviso visible en web y móvil para administradores |
| `suspendida` | Terminó el periodo de gracia sin renovación, o suspensión manual | Login bloqueado para todos los usuarios de la cuenta **excepto el administrador de cuenta**, que sólo ve una pantalla con el estado de la suscripción y datos de contacto. Checadas móvil y kiosco rechazadas. **No se borra ningún dato** |
| `cancelada` | Baja definitiva del cliente | Igual que suspendida; los datos se conservan según política de retención y se pueden exportar |

**Automatización** (scheduler diario de Laravel):
1. `cuentas:revisar-vencimientos` — calcula estatus según `fecha_vencimiento` y `dias_gracia`.
2. Recordatorios por correo a 30, 15, 7 y 1 día del vencimiento, y al entrar en gracia.
3. Al suspender: revoca tokens activos de la cuenta y registra auditoría.
4. Al registrar una renovación: crea la nueva suscripción y reactiva la cuenta al instante.

**Middleware `cuenta.vigente`** en todas las rutas excepto `/sistema/*`, login y la pantalla de estado de suscripción: responde `423 Locked` con código `CUENTA_SUSPENDIDA` para que móvil y web muestren el mensaje correcto.

**Límites del plan** validados en backend al crear empresas y al dar de alta / reingresar / importar empleados (cuenta de empleados con `estatus = alta` en todas las empresas de la cuenta).

---

## 4. Niveles de administración

| Nivel | Quién | Alcance | Funciones principales |
|---|---|---|---|
| **Administrador del sistema** | Equipo IBS | Toda la plataforma | Alta de cuentas y su administrador; catálogo de planes (límites); registro de renovaciones; suspender/reactivar; métricas globales (cuentas activas, por vencer, empleados totales); bitácora global; soporte con "ver como" auditado (sesión de soporte de sólo lectura con motivo y vencimiento; sin ella no ve datos de los clientes) |
| **Administrador de cuenta** (el que paga) | Cliente | Su cuenta y todas sus empresas | Crear/editar empresas dentro del límite del plan; usuarios y roles de su cuenta; ver plan, vigencia e historial de renovaciones; reportes consolidados del grupo |
| **Administrador de empresa** | Cliente | Empresas asignadas | Organización, empleados, políticas, turnos, kioscos, credenciales |
| **Recursos humanos** | Cliente | Empresas asignadas | Empleados, incidencias, permisos, correcciones, reportes |
| **Supervisor** | Cliente | Divisiones / departamentos asignados | Consultar asistencia de su área, revisar incidencias |
| **Autorizador de horas extra** | Cliente | Ámbito asignado | Revisar y aprobar/rechazar tiempo extra |
| **Empleado** | Cliente | Él mismo | Checar, ver su historial, solicitar permisos y tiempo extra (app móvil y portal web) |

Los roles de cliente son plantillas iniciales; cada cuenta puede crear roles propios combinando permisos.

---

## 5. Esquema de base de datos (propuesta)

> Todas las tablas incluyen `id` y `fecha_creacion` / `fecha_actualizacion`; las marcadas con † tienen además `fecha_eliminacion`.

### 5.1 Plataforma y comercial
| Tabla | Campos clave |
|---|---|
| `planes` | nombre, descripcion, limite_empresa, limite_empleado, incluye_facial, incluye_kiosco, activo |
| `cuentas` † | nombre, razon_social, rfc, correo_contacto, telefono, estatus (`activa`/`en_gracia`/`suspendida`/`cancelada`), fecha_suspension, motivo_suspension |
| `suscripciones` | cuenta_id, plan_id, fecha_inicio, fecha_vencimiento, dias_gracia, estatus (`vigente`/`vencida`/`cancelada`), registrado_por, nota |

> Sin tablas de pagos: la cobranza vive fuera del sistema. Cada renovación es un nuevo registro en `suscripciones`, lo que deja el historial completo.

### 5.2 Organización
| Tabla | Campos clave |
|---|---|
| `empresas` † | cuenta_id, **clave** (única global, 3–6 caracteres, se usa en el código de acceso), nombre, razon_social, rfc, zona_horaria, logo_ruta, configuracion (json), activo |
| `divisiones` † | empresa_id, clave, nombre, activo |
| `departamentos` † | empresa_id, division_id (null), clave, nombre, activo |
| `puestos` † | empresa_id, clave, nombre, activo |
| `empleados` † | empresa_id, **numero_empleado**, nombre, apellido_paterno, apellido_materno, curp, rfc, nss, correo, telefono, foto_ruta, **estatus (`alta`/`baja`)**, fecha_alta, fecha_baja, motivo_baja, usuario_id (null) — **UNIQUE (empresa_id, numero_empleado)** |
| `movimientos_estatus` | empleado_id, tipo (`alta`/`baja`/`reingreso`), fecha, motivo, usuario_id |
| `asignaciones_laborales` | empleado_id, empresa_id, division_id, departamento_id, puesto_id, jefe_empleado_id, fecha_inicio, fecha_fin (null = vigente), motivo |

### 5.3 Seguridad y acceso
| Tabla | Campos clave |
|---|---|
| `usuarios` † | cuenta_id (null = administrador del sistema), nombre, correo (único, null), **codigo_acceso** (único, null), contrasena, tipo (`sistema`/`cuenta`/`operativo`/`empleado`), debe_cambiar_contrasena, activo, intento_fallido, bloqueado_hasta, ultimo_acceso, token_recordar |
| `roles` | cuenta_id (null = rol plantilla de sistema), clave, nombre, descripcion, es_sistema |
| `permisos` | clave (p. ej. `empleados.crear`), modulo, descripcion |
| `roles_permisos` | rol_id, permiso_id |
| `usuarios_roles` | usuario_id, rol_id, empresa_id (null = toda la cuenta) |
| `usuarios_empresas` | usuario_id, empresa_id |
| `usuarios_ambitos` | usuario_id, empresa_id, tipo (`division`/`departamento`), referencia_id |
| `dispositivos` | usuario_id, identificador, plataforma, modelo, token_push, activo, ultimo_uso |
| `lotes_credenciales` | empresa_id, generado_por, filtro (json), total, estatus, archivo_ruta, fecha_expiracion |

### 5.4 Configuración de asistencia
| Tabla | Campos clave |
|---|---|
| `ubicaciones_laborales` † | empresa_id, nombre, direccion, latitud, longitud, radio_metro, poligono (json, opcional), activo |
| `politicas_asistencia` | empresa_id, nivel (`empresa`/`departamento`/`puesto`/`empleado`), referencia_id, nombre, activo |
| `versiones_politicas` | politica_asistencia_id, version, fecha_inicio_vigencia, fecha_fin_vigencia, permite_boton, permite_gps, permite_facial, permite_facial_gps, permite_kiosco, requiere_prueba_vida, permite_fuera_linea, configuracion (json), creado_por |
| `versiones_politicas_ubicaciones` | version_politica_id, ubicacion_laboral_id |
| `reglas_comida` | empresa_id, nivel, referencia_id, modalidad (`sin_descuento`/`tiempo_fijo`/`por_checada`/`flexible`), duracion_minuto, tolerancia_minuto, es_pagada, fecha_inicio_vigencia, fecha_fin_vigencia |
| `kioscos` † | empresa_id, ubicacion_laboral_id, clave, nombre, token_hash, activo, umbral_coincidencia, requiere_prueba_vida, horario_operacion (json), ultimo_latido |

### 5.5 Turnos y calendario
| Tabla | Campos clave |
|---|---|
| `turnos` † | empresa_id, clave, nombre, cruza_medianoche, tolerancia_entrada_minuto, tolerancia_salida_minuto, minimo_extra_minuto, activo |
| `dias_turnos` | turno_id, dia_semana, es_laboral, hora_entrada, hora_salida |
| `pausas_turnos` | turno_id, nombre, hora_inicio, duracion_minuto, es_pagada, requiere_checada |
| `rotaciones` | empresa_id, nombre, duracion_ciclo_dia |
| `pasos_rotaciones` | rotacion_id, posicion, turno_id (null = descanso) |
| `asignaciones_turnos` | empleado_id, turno_id (null), rotacion_id (null), posicion_inicial, fecha_inicio, fecha_fin |
| `dias_festivos` | empresa_id, fecha, nombre, es_obligatorio |
| `excepciones_calendario` | empresa_id, empleado_id (null), fecha, tipo, turno_id (null), motivo |

### 5.6 Registro y validación
| Tabla | Campos clave |
|---|---|
| `eventos_asistencia` | empresa_id, empleado_id, asignacion_laboral_id, tipo (`entrada`/`salida`/`salida_comida`/`regreso_comida`), fecha_hora_evento, fecha_hora_recepcion, metodo, origen (`movil`/`web`/`kiosco`/`manual`), latitud, longitud, precision_metro, ubicacion_laboral_id, es_dentro_geocerca, verificacion_facial_id, dispositivo_id, kiosco_id, version_politica_id, estatus (`aceptado`/`rechazado`/`pendiente_revision`/`anulado`), motivo_rechazo, **clave_idempotencia (UNIQUE)**, evento_origen_id, creado_por |
| `perfiles_faciales` | empleado_id, plantilla (embedding cifrado), version_modelo, calidad, estatus, consentimiento_ruta, fecha_consentimiento, registrado_por, fecha_expiracion |
| `verificaciones_faciales` | empleado_id, perfil_facial_id, kiosco_id, puntaje_coincidencia, puntaje_prueba_vida, resultado, detalle (json), imagen_ruta (con expiración) |

### 5.7 Cálculo, incidencias y horas extra
| Tabla | Campos clave |
|---|---|
| `ejecuciones_calculo` | empresa_id, fecha_desde, fecha_hasta, alcance (json), motivo, estatus, ejecutado_por, fecha_inicio, fecha_fin |
| `jornadas` | empleado_id, fecha, turno_id, asignacion_laboral_id, ejecucion_calculo_id, es_vigente, entrada_programada, salida_programada, entrada_real, salida_real, minuto_programado, minuto_trabajado, minuto_pausa, minuto_neto, minuto_retardo, minuto_salida_anticipada, minuto_extra_calculado, minuto_extra_autorizado, estatus (`completa`/`incompleta`/`ausencia`/`descanso`/`festivo`/`permiso`) |
| `intervalos_jornadas` | jornada_id, tipo (`trabajo`/`pausa`), inicio, fin, minuto, evento_inicio_id, evento_fin_id |
| `incidencias` | empresa_id, empleado_id, jornada_id, tipo, origen (`motor`/`manual`), minuto, estatus (`abierta`/`justificada`/`resuelta`/`descartada`), descripcion, resuelto_por, fecha_resolucion |
| `tipos_permisos` | empresa_id, clave, nombre, es_con_goce, requiere_autorizacion |
| `permisos_laborales` | empleado_id, tipo_permiso_id, fecha_inicio, fecha_fin, estatus, motivo, autorizado_por |
| `ajustes_asistencia` | empleado_id, evento_asistencia_id / jornada_id, tipo, valor_anterior (json), valor_nuevo (json), motivo, solicitado_por, estatus, autorizado_por |
| `solicitudes_tiempo_extra` | jornada_id, empleado_id, minuto_calculado, minuto_solicitado, minuto_aprobado, motivo, estatus (`pendiente`/`aprobada`/`parcial`/`rechazada`), solicitado_por, revisado_por, fecha_revision, comentario |

### 5.8 Auditoría
| Tabla | Campos clave |
|---|---|
| `auditorias` | usuario_id, cuenta_id, empresa_id, accion, entidad, entidad_id, valor_anterior (json), valor_nuevo (json), motivo, ip, agente_usuario |
| `historiales_aprobaciones` | entidad, entidad_id, paso, decision, usuario_id, comentario |
| `sesiones_soporte` | usuario_id, token_id, cuenta_id, motivo, fecha_inicio, fecha_vencimiento, fecha_cierre, ip |
| `accesos_soporte` | sesion_soporte_id, empresa_id, metodo, ruta, codigo_respuesta |

---

## 6. Empleados: estatus, número único y credenciales

### 6.1 Estatus alta / baja
- `empleados.estatus` ∈ {`alta`, `baja`} con `fecha_alta`, `fecha_baja`, `motivo_baja`; cada cambio se registra en `movimientos_estatus`.
- **Al dar de baja**: se desactiva su usuario, se revocan sus tokens, se rechazan checadas posteriores a `fecha_baja`, el motor de cálculo deja de generar jornadas/faltas después de esa fecha y deja de contar para el límite del plan.
- **Reingreso**: vuelve a `alta` conservando el mismo registro, número e historial; reactiva el usuario (con nueva contraseña si así se elige).
- Los listados filtran por estatus (por defecto sólo `alta`).

### 6.2 Número de empleado único por empresa
- Índice `UNIQUE (empresa_id, numero_empleado)` en BD (incluye bajas y registros eliminados lógicamente, para que un número nunca se reutilice y el historial no se confunda).
- Validación en `FormRequest` con `Rule::unique('empleados')->where('empresa_id', …)` para dar un mensaje claro.
- En **importación masiva (Excel/CSV)**: validar duplicados dentro del archivo y contra la BD antes de insertar; reporte de errores por fila; inserción en transacción.
- El mismo número puede existir en otra empresa del mismo grupo (son empresas distintas).

### 6.3 Generación masiva de credenciales
**Formato (decidido)**
- **Código de acceso (usuario)**: `{clave_empresa}-{numero_empleado}` → `IBS-0123`. El guion es necesario: sin él, la empresa `NOR` con el empleado `1A` y la empresa `NOR1` con el empleado `A` darían el mismo código. Es estable porque la clave de empresa y el número de empleado no se pueden cambiar.
- **Contraseña**: generada aleatoriamente para cada empleado, sencilla de teclear: palabra corta + 4 dígitos (`Sol4821`, `Mar7350`) o 6–8 caracteres de un alfabeto sin caracteres ambiguos (sin `0/O`, `1/l/I`). El formato se configura por empresa.
- Se guarda sólo el hash (bcrypt). La contraseña en claro **sólo existe en el resultado del lote**.

**Flujo**
1. RH selecciona empleados (todos en alta sin credencial, por departamento, o selección manual).
2. La API encola un job (`GenerarCredencialesJob`) que crea/actualiza `usuarios` ligados a `empleados.usuario_id`, asigna rol *Empleado* y registra el `lote_credenciales`.
3. Se genera un archivo descargable (PDF con tarjetas/gafetes imprimibles y Excel), cifrado en almacenamiento y **expira en 24–48 h**.
4. Opcional por empresa: `debe_cambiar_contrasena = true` para forzar cambio en el primer ingreso.
5. Regeneración individual o masiva (restablecer contraseña) con auditoría.

**Seguridad (porque las contraseñas son simples)**
- Rate limit por código de acceso + IP; bloqueo temporal tras 5 intentos fallidos (`intento_fallido`, `bloqueado_hasta`).
- El usuario empleado sólo tiene permisos sobre sí mismo.
- Opcional: vincular la app móvil a un dispositivo registrado.

### 6.4 Login unificado
`POST /api/v1/autenticacion/login` acepta `correo` **o** `codigo_acceso` + `contrasena`. Valida: usuario activo → empleado en `alta` → cuenta vigente. Devuelve token, perfil, empresas accesibles, permisos y la política efectiva (para que el móvil sepa qué métodos de checada mostrar).

---

## 7. Servicios de dominio (API)

| Servicio | Responsabilidad |
|---|---|
| `ServicioSuscripcion` | Estatus de cuenta, vencimientos, gracia, suspensión, renovaciones, límites del plan |
| `ServicioCredenciales` | Generación masiva, restablecimiento, exportación de lotes |
| `ResolvedorPoliticaAsistencia` | Política efectiva por empleado y fecha (empleado → puesto → departamento → empresa; restricciones de seguridad prevalecen) |
| `ServicioEventoAsistencia` | Registrar, validar, idempotencia, eventos fuera de secuencia, revisión manual |
| `ServicioVerificacionFacial` | Enrolamiento, verificación 1:1, identificación 1:N para kiosco y prueba de vida, ejecutando modelos ONNX dentro de Laravel; detrás de la interfaz `ProveedorFacial` |
| `ServicioValidacionGeocerca` | Distancia/polígono contra ubicaciones autorizadas |
| `ServicioCalendarioTurno` | Turno aplicable por día (fijo, rotativo, festivos, excepciones, cruce de medianoche) |
| `ServicioCalculoAsistencia` | Jornadas, intervalos, pausas, retardos, faltas, incidencias; recálculo con historial |
| `ServicioTiempoExtra` | Cálculo vs. solicitud vs. autorización |
| `ServicioReportes` | Consultas filtradas por ámbito; exportación Excel/PDF |
| `ServicioAuditoria` | Bitácora (observer de modelos + llamadas explícitas) |

Paquetes sugeridos: `laravel/sanctum`, `maatwebsite/excel` (importar/exportar), `barryvdh/laravel-dompdf` (tarjetas y reportes), `laravel/horizon` (colas), Pest para pruebas.

### 7.1 Reconocimiento facial dentro de Laravel (sin Python)
Todo el procesamiento biométrico ocurre **dentro de la API Laravel, en nuestro servidor**; ninguna imagen sale a terceros y no hay servicios adicionales.

- **Motor**: [`ankane/onnxruntime`](https://github.com/ankane/onnxruntime-php) — ONNX Runtime para PHP vía la extensión **FFI**. Permite ejecutar modelos de visión en formato `.onnx` directamente desde PHP (Linux y Windows; GPU opcional).
- **Preprocesamiento de imagen** en PHP con **GD** (incluida en PHP): decodificar, corregir orientación EXIF, redimensionar y alinear el rostro (similitud con los 5 puntos faciales, interpolación bilineal) a 112×112.
- **Modelos ONNX con licencia que permite uso comercial** (se guardan en `storage/app/modelos/`, versionados):
  - Detección + 5 puntos faciales: OpenCV Zoo **YuNet** (MIT).
  - Reconocimiento (embedding de 128 valores): OpenCV Zoo **SFace** (Apache 2.0).
  - Prueba de vida (hecha en la fase 8 con la opción a): **reto activo sin modelo extra**: el cliente envía 3 cuadros mientras el empleado gira la cabeza y la API verifica con los puntos de YuNet que el giro ocurrió y que es la misma persona en todos. Queda como opción futura convertir MiniFASNet (*Silent-Face-Anti-Spoofing*, Apache 2.0; sólo publica pesos de PyTorch) a ONNX una sola vez para prueba pasiva.
  - ⚠️ Evitar los modelos preentrenados de InsightFace (`buffalo_l`, etc.): su licencia es sólo para investigación no comercial. Revisar la licencia de cualquier modelo antes de adoptarlo.
- **Clases en la API** (`app/Servicios/Facial`, detrás de la interfaz `ProveedorFacial` para poder cambiar de motor sin tocar el resto):
  - `ImagenRgb` (GD) → decodifica, corrige orientación EXIF y reduce fotos grandes.
  - `DetectorRostro` (YuNet) → caja + 5 puntos faciales + confianza.
  - `AlineadorRostro` (GD) → rostro alineado 112×112.
  - `ExtractorPlantilla` (SFace) → vector de 128 valores normalizado.
  - `MotorFacialOnnx` → orquesta lo anterior, exige un solo rostro de tamaño suficiente y calcula la similitud coseno.
  - Comandos: `facial:descargar-modelos`, `facial:comparar {a} {b}`, `facial:evaluar {carpeta}` (calibración con fotos reales).
- **Rendimiento**: los modelos son ligeros (CPU, decenas de ms por inferencia). Para no recargarlos en cada petición se recomienda **Laravel Octane** (FrankenPHP o Swoole), que los mantiene en memoria; sin Octane funciona igual con mayor latencia por la carga del modelo.
- **Requisitos del servidor**: PHP 8.2+ con `ext-ffi` (en CLI basta cargarla; en FPM/Octane `ffi.enable=true` o precarga) y `ext-gd`, librería compartida de ONNX Runtime (la descarga Composer con `OnnxRuntime\Vendor::check`). Requiere **VPS o servidor propio**; los hostings compartidos normalmente deshabilitan FFI.
- **Riesgo y mitigación**: el ecosistema PHP para visión es más pequeño que el de Python. Se hace una **prueba de concepto de 1 semana al inicio** (ver fase 0) que mida precisión, falsos positivos y latencia con fotos reales antes de comprometer la fase 8.
- **Descartado**: calcular el embedding en el cliente (JS / móvil) y sólo compararlo en Laravel. Contradice el requisito de procesar en servidor y un embedding enviado por el cliente se puede falsificar.
- **Almacenamiento**: los embeddings se guardan **cifrados** en `perfiles_faciales.plantilla` (cifrado de Laravel con llave dedicada). Se recomienda 3–5 capturas por empleado en el enrolamiento.
- **Kiosco (1:N)**: Laravel obtiene el embedding de la captura y lo compara contra los embeddings de la empresa del kiosco (caché en Redis por empresa; con miles de empleados basta comparación por similitud coseno en memoria). Si el mejor puntaje no supera el umbral, o los dos mejores están demasiado cerca, se rechaza o se marca como `pendiente_revision`.
- **Móvil (1:1)**: el empleado ya está autenticado; sólo se verifica contra su propio perfil.
- **Umbrales** configurables por kiosco/política; se calibran con pruebas reales en la fase 8.
- Funciona en CPU; si la carga crece se agregan workers/réplicas de la API o GPU (ONNX Runtime con CUDA) sin cambiar el código de dominio.

---

## 8. Aplicación móvil (Expo)

- **Stack**: Expo SDK estable, Expo Router, TypeScript, TanStack Query, Zustand, `expo-secure-store`, `expo-location`, `expo-camera`, `expo-sqlite` (cola fuera de línea), `expo-notifications`. Builds con EAS (Android / iOS).
- **Pantallas**:
  - Login (código de acceso + contraseña) y cambio de contraseña obligatorio.
  - Barra inferior: Inicio, Historial, Extra, Permisos y Perfil.
  - Inicio: estado de la jornada de hoy, turno, botón redondo con la checada que sigue (usa el método más seguro que permite la política: facial + GPS, facial, GPS o botón) y las checadas del día en línea de tiempo.
  - Captura facial guiada (cuando aplique) y validación GPS con mensaje claro si está fuera de la geocerca.
  - Historial de checadas de 14 días; tiempo extra para solicitar.
  - Solicitud de permisos (tipo y fechas) y retiro de lo pendiente.
  - Perfil (datos del empleado) / cerrar sesión.
  - Pantallas de estado: cuenta suspendida, empleado dado de baja, sin conexión.
- **Fuera de línea**: cada checada lleva `clave_idempotencia` (UUID generado en el dispositivo) y la hora del dispositivo; si no hay red se encola y se sincroniza después. El servidor registra ambas horas y decide (aceptar / pendiente de revisión) según política. Facial requiere conexión.
- Fase posterior: vista de supervisor (aprobaciones rápidas).

## 9. Aplicación web (Next.js)

- **Stack**: Next.js App Router, TypeScript, Tailwind + shadcn/ui, TanStack Query y TanStack Table, react-hook-form + zod, autenticación BFF con cookie `httpOnly` y `middleware.ts` para proteger rutas.
- **Áreas**:
  - `/sistema` — administrador del sistema: cuentas, planes, renovaciones, suspensión/reactivación, tablero global.
  - `/cuenta` — administrador de cuenta: empresas, usuarios y roles, vigencia de la suscripción, reportes consolidados.
  - `/empresas/[empresa]/…` — organización, empleados (alta/baja, importación, credenciales masivas), políticas, ubicaciones y geocercas (mapa), turnos y rotaciones, calendario, kioscos, incidencias, permisos, correcciones, horas extra, reportes, auditoría.
  - Portal del empleado: `/` (jornada de hoy y checada desde el navegador con los métodos que su política permite), `/mi-asistencia` (checadas de 14 días), `/mi-tiempo-extra` y `/mis-permisos`.
  - `/kiosco` — pantalla completa, sin menú, autenticada con token de dispositivo; sólo reconocimiento facial y checada automática al detectar un rostro.
- Selector de empresa activa para usuarios con acceso a varias empresas.
- Banner de "suscripción por vencer / en gracia" para administradores.

---

## 10. Plan por fases

| Fase | Contenido | Repos | Estimación* |
|---|---|---|---|
| **0. Fundaciones** | Crear proyectos (Laravel 12, Expo, Next.js), Docker (MySQL, Redis), CI, linters, modelo base y macros de nomenclatura, Sanctum, RBAC propio, auditoría base, middleware de ámbito. **Prueba de concepto facial en PHP** (ONNX Runtime + YuNet + SFace + MiniFASNet): precisión y latencia con fotos reales | API, web, móvil | 3 sem |
| **1. Plataforma SaaS** | Planes, cuentas, suscripciones y renovaciones manuales, scheduler de vencimientos, suspensión/reactivación, middleware `cuenta.vigente`, paneles `/sistema` y `/cuenta` | API, web | 2–3 sem |
| **2. Organización y empleados** | Empresas (con límite), divisiones, departamentos, puestos, empleados con alta/baja y número único, asignaciones laborales con historial, importación Excel, usuarios y roles de cliente | API, web | 3 sem |
| **3. Credenciales y login móvil** | Generación masiva, PDF/Excel de credenciales, login por código, cambio de contraseña, bloqueo por intentos; app móvil: login, perfil, estados | API, web, móvil | 2 sem |
| **4. Políticas, ubicaciones y turnos** | Políticas por nivel con versiones, resolvedor, ubicaciones/geocercas, reglas de comida, turnos fijos/rotativos/nocturnos, festivos, excepciones | API, web | 3–4 sem |
| **5. Checadas (botón + GPS)** | Eventos de asistencia, idempotencia, cola fuera de línea, validación de geocerca, revisión manual | API, móvil, web | 2–3 sem |
| **6. Motor de cálculo** | Jornadas, intervalos, pausas, cruce de medianoche, retardos, faltas (sólo tras verificar turno/calendario/permisos), incidencias, permisos laborales, correcciones con historial, recálculo | API, web | 4 sem |
| **7. Horas extra** | Cálculo, solicitud, revisión y autorización separados | API, web, móvil | 1–2 sem |
| **8. Reconocimiento facial y kiosco** | Módulo facial en Laravel (ONNX Runtime + Octane), consentimiento, enrolamiento, verificación 1:1 e identificación 1:N, prueba de vida, calibración de umbrales, kiosco web por empresa, facial en móvil | API, web, móvil | 4 sem |
| **9. Reportes y tableros** | Los 9 reportes iniciales, filtros por ámbito, exportación, tableros por empresa y consolidado de cuenta | API, web | 2–3 sem |
| **10. Estabilización y salida** | Pruebas de carga, seguridad, criterios de aceptación, piloto con un cliente, publicación en tiendas | Todos | 2–3 sem |
| **12. Integración con Microsip Nómina** | Agente local, catálogos desde Microsip, periodos y cierre, horas extra dobles/triples, saldo de vacaciones, prenómina y exportación en vivo (sección 13) | API, web, agente | 4–6 sem |

\* Estimación orientativa para un equipo pequeño (1 back + 1 front/móvil). Las fases 2–3 y 4 pueden avanzar en paralelo entre backend y frontend una vez fijados los contratos de API.

**MVP comercializable** = fases 0–7 (sin facial). Facial y kiosco se agregan como función del plan.

---

## 11. Calidad, seguridad y despliegue

- **Pruebas**: Pest (unitarias para el motor de cálculo con casos de turnos nocturnos, rotativos, comida y festivos; de integración por endpoint y por ámbito de permisos). Pruebas específicas de aislamiento: un usuario nunca debe ver datos de otra cuenta/empresa/departamento.
- **Seguridad**: HTTPS obligatorio, rate limiting, cifrado de imágenes biométricas en reposo, expiración de imágenes y archivos de credenciales, auditoría de acciones sensibles, revocación de tokens al suspender/dar de baja.
- **Privacidad (México, LFPDPPP)**: los datos biométricos son datos sensibles → aviso de privacidad y **consentimiento expreso** del empleado antes del enrolamiento facial; política de conservación y eliminación; la ubicación sólo se captura al checar.
- **Zonas horarias**: guardar en UTC, calcular con `empresas.zona_horaria`.
- **Despliegue**: API en VPS con Laravel Octane (FrankenPHP) o PHP-FPM + Nginx, PHP con `ext-ffi` y `ext-gd`, MySQL, Redis, Horizon y scheduler; web en Vercel o el mismo servidor (Node); móvil por EAS Build/Submit. Ambientes: local, pruebas, producción.

---

## 12. Decisiones

### Tomadas
| Tema | Decisión |
|---|---|
| Contraseña de empleados | Generada automáticamente, distinta por empleado y sencilla de teclear (sección 6.3) |
| Reconocimiento facial | En nuestro servidor, sin nube y **sin Python**: modelos ONNX ejecutados dentro de Laravel con `ankane/onnxruntime` (sección 7.1) |
| Cobros, precios y pasarela | Fuera del alcance de Kron; el sistema sólo controla la vigencia de la suscripción (sección 3) |
| Checada desde web | Permitida para el empleado desde su portal con los métodos que su política permite (no el de kiosco); queda con origen `web` |
| Acceso del administrador del sistema | Sin acceso a datos de clientes salvo una sesión de soporte abierta con motivo y vencimiento: sólo lectura, cada consulta registrada en `accesos_soporte` y nada en la bitácora del cliente |

### Pendientes
1. **Duración del periodo de gracia** y si en estatus `en_gracia` los empleados deben ver algún aviso.
2. **Traslado de un empleado entre empresas del mismo grupo**: propuesta = baja en una y alta en la otra (nuevo número), con referencia opcional entre ambos registros.
3. **Catálogo definitivo** de incidencias, permisos y reglas de horas extra (quién autoriza y desde cuándo un tiempo adicional es candidato).
4. **Escritura en Microsip** (sección 13.6): si existe una importación oficial de excepciones o si el agente escribe las tablas y calcula los campos derivados; uso de las horas especiales; si los retardos se envían como horas de falta.

---

## 13. Integración con Microsip Nómina (fase 12)

Objetivo: que RH no vuelva a capturar a mano faltas, horas extra ni vacaciones en Microsip. Microsip vive en la red del cliente (Firebird) y RH lo usa desde su PC, así que la integración es un **agente local instalado en la PC de RH** que lee y escribe Microsip, con una API en `127.0.0.1` que consume la página de Kron abierta en esa misma PC.

### 13.1 Agente
- Programa .NET para Windows: corre como **servicio** al encender la PC y levanta una API local en `http://127.0.0.1:47800` (sólo en esa dirección, nunca en la red).
- Lo descargan el **administrador de empresa o RH** desde Configuración → Integración Microsip (permiso nuevo `integracion.administrar`). Instalador firmado digitalmente y actualización automática.
- Vinculación con **código de un solo uso** (igual que los kioscos) → credencial propia del agente, ligada a la empresa o empresas de Kron; se desactiva desde el portal.
- En el agente sólo se configura **dónde está la base** (servidor, puerto, ruta del `.FDB`; `Kron.AgenteMicrosip.exe configurar`). **No guarda usuario ni contraseña.**
- **Usuario y contraseña de Microsip se piden al importar o exportar** (decisión del 04/11/2026): el portal los manda directo al agente en `127.0.0.1` (`POST /sesion`), nunca al servidor de Kron. Los usuarios de Microsip son usuarios de Firebird con el rol `USUARIO_MICROSIP` (permisos sobre todas sus tablas), así que el agente se conecta con ellos: si la conexión entra, la contraseña es válida y tiene permiso. La sesión vive sólo en memoria y vence tras 15 minutos sin uso (encabezado `X-Sesion-Microsip`); máximo 5 intentos de inicio por minuto.
- Tabla `agentes_microsip` (empresa, nombre del equipo, versión, último reporte, estatus) y en el portal "En línea · último reporte hace 5 min".

### 13.2 Importación desde Microsip (sólo lectura, al presionar *Importar*)
Sin contraseña guardada no hay sincronización en segundo plano: al presionar **Importar** (con la sesión de Microsip abierta) el agente lee y sube a Kron:
- Departamentos, puestos y empleados (número, RFC, NSS, fecha de alta, estatus); la primera vez con **revisión previa** (se reutiliza la importación de Excel: todo o nada, errores por renglón); después se aplican solos los cambios y las bajas quedan como propuesta para RH.
- Frecuencias de pago, nóminas abiertas (`NOMINAS` con `APLICADO = 'N'`) y conceptos (`CONCEPTOS_NO`).
- Saldos de vacaciones por aniversario (`PERIODOS_VAC` menos `USOS_PERIODOS_VAC`), para que el empleado vea su saldo real en la app.
- Cada registro de Kron guarda su **clave de Microsip** (`clave_externa`) para actualizar en vez de duplicar.

### 13.3 Prenómina y exportación en vivo
1. RH abre **Prenómina** en Kron desde su PC. La página consulta el agente local (`GET /estado`), pide usuario y contraseña de Microsip (`POST /sesion`) y muestra las nóminas abiertas en ese momento (`GET /nominas`).
2. Por empleado: faltas (días y horas), vacaciones del periodo, horas extra dobles y triples, incapacidades; compara contra lo que **ya está capturado** en esa nómina de Microsip y lo marca (reemplazar u omitir).
3. Avisos que impiden un envío limpio: empleados sin clave de Microsip, checadas en revisión, extra sin autorizar, periodo de Kron sin cerrar.
4. **Exportar a Microsip** → Kron crea el lote y un **código firmado, de un solo uso y corta vigencia** → la página lo pasa al agente (`POST /lotes`).
5. El agente **descarga el lote directo de la API de Kron** (no confía en lo que mande el navegador), valida que la nómina siga sin aplicar y escribe en una sola transacción. La página muestra el avance (`GET /lotes/{id}/avance`) y el agente reporta el resultado por renglón **directo a Kron** (bitácora confiable).
6. Reexportar la misma nómina reemplaza lo que escribió el lote anterior; mientras la nómina siga abierta se puede **revertir**. Lo escrito queda a nombre de quien exportó (`USUARIO_CREADOR` = su usuario de Microsip, como si lo hubiera capturado) y marcado con `USUARIO_AUT_CREACION = 'KRON'` (Microsip no usa ese campo: vacío en todo el historial de IBS2019).

### 13.3.1 Estado del agente (04/11/2026, versión 0.4.0 instalada)
- Hecho: servicio de Windows e instalador (Inno Setup), `GET /estado`, `POST|DELETE /sesion` (usuario de Microsip), `GET /nominas`, **`POST /lotes`** (escribe o simula; todo o nada; sustituye lo que Kron escribió antes; capturas manuales: error/omitir/reemplazar; vacaciones repartidas entre aniversarios) y **`DELETE /nominas/{id}/exportacion`** (revertir). Probado contra IBS2019 (nómina 2511015): valores idénticos a las tres pruebas validadas en Microsip, reexportación sin duplicados y reversión que restaura los saldos de vacaciones.
- **Prueba final aprobada (nómina 2511015):** lote de 5 empleados escrito por el servicio 0.3.0 y calculado en Microsip sin editar nada y sin errores; los cinco pagos coinciden al centavo con lo esperado (falta de 1 y 2 días, retardo con préstamo liquidado y sin puntualidad, horas extra con Infonavit, vacaciones con su documento pagado).
- **Vinculación con Kron (04/11/2026)**: API — tablas `agentes_microsip` y `ordenes_microsip`, permisos `integracion.administrar` (alta, código de 24 h, desactivar; administrador de empresa) y `microsip.exportar` (crear órdenes; también RH). Agente → `POST /api/v1/agente-microsip/vinculacion` (código → credencial; hash en Kron, DPAPI en la PC), `latido` cada 15 min (en línea si < 30 min), `ordenes/toma` (código de un solo uso, 10 min, sólo de su empresa) y `ordenes/{id}/resultado`. Portal → `GET|POST|PUT agentes-microsip`, `POST agentes-microsip/{id}/codigo`, `GET|POST ordenes-microsip`, `GET ordenes-microsip/{id}`. Agente local → `POST /vinculacion {codigo}` y `POST /ordenes {codigo}` (sustituyen a `/lotes` y a la reversión directa, ya retirados). 6 pruebas nuevas en `IntegracionMicrosipTest`; suite completa 139 correctas. Probado de punta a punta en desarrollo (portal → Kron → agente → Microsip → resultado en Kron).
- **Versión 0.4.0 (04/11/2026)**: instalador `KronAgenteMicrosip-0.4.0.0.exe` con la vinculación y las órdenes de Kron; instalado en la PC de RH. Al actualizar desde 0.3.0 el instalador no sobrescribe `appsettings.json`: hay que agregar a mano `Kron.UrlApi` y `Kron.OrigenesPermitidos` y reiniciar el servicio (en una instalación nueva vienen vacíos y también hay que llenarlos).
- Rechaza lo no validado y pide capturarlo en Microsip: frecuencias que no sean semanales con séptimo, empleados con incapacidad en el periodo, altas en el periodo con vacaciones.
- **Portal — Configuración → Integración Microsip (04/11/2026)**: lista de agentes (en línea / fuera de línea / sin vincular, PC, versión, último reporte), alta, desactivar y **vincular esta PC** en un clic: el portal detecta el agente en `127.0.0.1:47800` (`GET /estado`), genera el código en Kron y se lo pasa al agente (`POST /vinculacion`); sin agente en la PC muestra el código y qué revisar (servicio, `OrigenesPermitidos`). Menú: administrador de cuenta y permiso `integracion.administrar`.
- **Importación de empleados (04/11/2026, agente 0.5.0)**: orden `importar` (`POST|GET empresas/{e}/importaciones-microsip`, `POST …/{id}/aplicacion`; permiso `empleados.importar`). El agente lee `DEPTOS_NO`, `PUESTOS_NO` y `EMPLEADOS` (número, nombres, RFC, CURP, `REG_IMSS`, ingreso, estatus) y lo sube a Kron como resultado de la orden; el navegador sólo recibe conteos. Kron arma la revisión previa (altas, cambios campo por campo, por revisar, activos en Kron sin Microsip, catálogos nuevos, avisos, errores) y se aplica todo o nada. Columna `clave_externa` (EMPLEADO_ID / DEPTO_NO_ID / PUESTO_NO_ID) en `empleados`, `departamentos` y `puestos`; la primera vez se liga por número de empleado y por nombre de catálogo. Bajas (05/11/2026, agente 0.5.1): activo en Kron y de baja en Microsip → baja con la fecha y causa (catálogo del IMSS) de su nómina de liquidación (`TIPO_NOM = 'L'`, un día, posterior a `FECHA_INGRESO`; Microsip no guarda la fecha de baja en `EMPLEADOS`; en IBS2019 la tienen 431 de 451 bajas); sin liquidación, con fecha anterior a su alta en Kron o con días trabajados en Kron después de esa fecha queda por revisar. Los reingresos quedan por revisar; RFC/CURP/NSS inválidos o CURP repetida se omiten con aviso; número de un empleado eliminado o ya ligado a otro de Microsip es error. Lo leído vence a las 24 h y, al aplicarse o pedir otra importación, se borra (trae datos personales). Siempre con revisión previa (no se aplican solos los cambios posteriores, a diferencia de lo planeado). Portal: Empleados → Importar desde Microsip. 4 pruebas en `ImportacionMicrosipTest`; suite 143 correctas.
- **Prenómina y exportación (05/11/2026)**: `GET empresas/{e}/prenomina?fecha_inicial&fecha_final&descontar_retardos` y `POST …/prenomina/exportacion` (permiso `microsip.exportar`; exige alcance de toda la empresa porque el lote reemplaza lo que Kron escribió en la nómina). Kron arma el lote con sus datos (el navegador sólo elige nómina, opciones y a quién excluir): faltas = incidencias de falta abiertas o resueltas (las justificadas o descartadas no descuentan) + días de permiso sin goce; falta parcial = retardos y salidas anticipadas (opcional); horas extra = sólo autorizadas, con días; vacaciones = días laborales de permisos `VAC`, uno por permiso; incapacidad sólo como aviso (Microsip la toma de su carpeta). Avisos: incidencias sin atender, checadas en revisión, extra sin autorizar, sin clave de Microsip, periodo sin terminar; no exportables: sin clave, falta parcial > 9:59 h, extra > 99:59 h, vacaciones > 6 días. Portal: Asistencia → Prenómina (sesión de Microsip, nóminas abiertas del agente, tabla por empleado con casilla para excluir, capturas manuales error/omitir/reemplazar, séptimo con vacaciones, **Simular**, **Exportar** y **Revertir lo exportado**; muestra lo escrito por empleado con importes). 3 pruebas en `PrenominaTest`.
- **Corrección en el motor de cálculo (05/11/2026)**: al recalcular un día, las incidencias del motor que seguían aplicando se marcaban descartadas (p. ej. el retardo desaparecía al checar la salida): `Eloquent\Collection::except()` filtra por id del modelo, no por tipo. Corregido con `toBase()` y prueba en `CalculoAsistenciaTest`. Las ya descartadas por este error (sin `resuelto_por`) se reabren solas al recalcular esos días.
- Pendiente: probar importación y exportación con un usuario de Microsip real (agente 0.5.0), avance en vivo (`GET /lotes/{id}/avance`; hoy la escritura de ~100 empleados es síncrona), importar frecuencias de pago, conceptos y saldos de vacaciones, premios de puntualidad y asistencia (`conceptos_desactivados`), cierre de periodos en Kron.

### 13.4 Escritura en Microsip (orden obligatorio)
Confirmado en una base real (IBS2019, solo lectura):
1. **Documento de vacaciones**: `VACACIONES` (empleado, días, descripción "Del dd/mm/aaaa al dd/mm/aaaa", estatus) y su consumo del saldo en `USOS_PERIODOS_VAC` contra el aniversario en `PERIODOS_VAC` (el más antiguo con saldo y sin caducar). Al pagar, Microsip lo liga en `PAGOS_NOMINA_VAC`.
2. **Excepciones particulares**: un renglón de `EXCEP_EMPLEADOS` por empleado y nómina (`NOMINA_ID`):

| Kron | Microsip | Formato observado |
|---|---|---|
| Días de vacaciones del periodo | `DIAS_VAC` | número |
| Faltas (incluye parciales) | `FALTAS` | texto de 5 (días, horas, minutos): `"01122"` ≈ 1 día 1:22 |
| Horas extra | `HORAS_EXT`, `DIAS_EXT` | texto de 4 (horas y minutos): `"0336"` = 3:36; días con extra |
| Horas especiales | `HORAS_ESP`, `DIAS_ESP` | igual que horas extra |
| Incapacidad | `DIAS_INCAP` | número |

`EXCEP_EMPLEADOS_DET` guarda conceptos por empleado (p. ej. premios de puntualidad y asistencia): fase posterior, Kron podría decidir quién los gana.

### 13.4.1 Fórmulas deducidas del historial (IBS2019 local, 23,070 excepciones ordinarias 2021–2025)
Flujo en Microsip: **apertura** (`NOMINAS`, la hace RH) → **excepciones** (`EXCEP_EMPLEADOS`, parten de la apertura) → **pagos** (`PAGOS_NOMINA`, al calcular). Los triggers sólo generan IDs (`-1` → `GEN_ID(ID_DOCTOS,1)`) y marcan el periodo vacacional consumido; todo lo demás lo calcula Nomina.exe, así que el agente debe replicarlo. Redondeo decimal a 2 posiciones, mitad hacia arriba. Notación: `SD` = salario diario del empleado, `J` = jornada en horas (8).

| Campo | Regla | Coincidencia |
|---|---|---|
| Apertura `DIAS_A_COT` | días del mes ÷ nóminas ordinarias cuya fecha cae en el mes (31/4 = 7.75, 31/5 = 6.2) | 220/224 |
| Apertura `ULT_NOMINA_MES` | última nómina ordinaria del mes | 221/224 |
| `DIAS_A_COT` | = apertura; si el empleado ingresó dentro del periodo, días naturales desde el ingreso | 99.97 % |
| `DIAS_HRS_PAGAR_A7` | 6 − días de vacaciones; alta en el periodo: días desde ingreso × 6/7 | 99.9 % |
| `DIAS_HRS_PAGAR` | `A7` + 1 si hay vacaciones (séptimo completo, valor que RH deja tras editar; la importación oficial deja `A7` × 7/6); sin vacaciones 7; alta en el periodo: días desde ingreso | 99 % |
| `FALTAS_A7` | lo capturado, texto `DDHMM` (días, horas, minutos; un día = J horas) | — |
| `FALTAS` | `min(redondear(FALTAS_A7_en_días × 7/6), días del periodo)` convertido a `DDHMM` | 100 % |
| `IMPORTE_FALTAS` | `FALTAS_en_días × SD` | 99.6 % (resto: cambio de salario de enero) |
| `DIAS_AUS_IMSS` | días completos de `FALTAS_A7`; desde 7 h de falta parcial cuenta como día (configurable) | 99.4 % |
| `HORAS_EXT`, `DIAS_EXT` | lo capturado, texto `HHMM`, y días con extra | — |
| `IMPORTE_HORAS_EXT` | `horas × redondear(SD / J) × 2` (en IBS2019 todo como dobles, incluso semanas > 9 h) | 99.95 % |
| `DIAS_INCAP` | lo toma Microsip de la carpeta de incapacidades; no reduce días a pagar en la excepción, se descuenta al calcular el pago | — |

Pendientes de esta parte: en empates de medio centavo Microsip redondea hacia arriba en 91 de 109 casos (diferencia máxima $0.01); confirmar en la prueba con Microsip si *Calcular nómina* usa los importes de la excepción o los recalcula; IBS2019 no usa horas especiales (concepto 105 sin movimientos).

**Prueba en Microsip (04/11/2026, IBS2019 local, nómina 2507542, 5 excepciones escritas por el agente y *Calcular nómina* en Microsip): aprobada.**
- Microsip **respeta lo escrito**: sueldo + séptimo = días a pagar × SD − `IMPORTE_FALTAS` al centavo; horas extra pagadas con el importe de la excepción; `DIAS_TRAB` = días a pagar − faltas.
- Vacaciones: el documento (estatus `A`) se ligó solo en `PAGOS_NOMINA_VAC` y pasó a `P`; concepto Vacaciones = días × SD; séptimo completo.
- **El detalle es obligatorio**: una excepción sin `EXCEP_EMPLEADOS_DET` se paga *sin* conceptos periódicos (se perdieron vales y caja de ahorro). Los empleados **sin** excepción sí reciben sus periódicos, préstamos, Fonacot e Infonavit automáticamente. Regla del agente: escribir excepción sólo a quien tenga incidencias y copiar siempre sus periódicos (`CONCEPTOS_EMP` no suspendidos) y préstamos activos (`PRESTAMOS_EMP`).
- `ACTIVO = 'N'` en un premio se respeta (no se pagó puntualidad). Los premios se pagan aunque haya faltas si no se desactivan: Kron puede decidirlo (falta → sin asistencia, retardo → sin puntualidad), configurable por empresa.
- Al calcular, Microsip dejó la nómina **aplicada**; el agente ya rechaza escribir en nóminas aplicadas o con pagos.
- Segunda prueba (nómina 2508713): Infonavit (3929, viene en `CONCEPTOS_EMP`) cobrado igual que sin excepción; préstamos copiados de `PRESTAMOS_EMP` (`ESTATUS = 'A'`, `FECHA_INI_RET` ≤ fin del periodo) con cuota = mínimo(cuota, saldo) — un saldo de $0.02 se cobró y el préstamo pasó a `L`; retardo de 0:30 como falta parcial descontado al centavo.
- Error "otro usuario canceló la operación" (2.ª prueba): al guardar no cambió ningún dato y **no se reprodujo** en la 3.ª prueba (nómina 2509868, con rastreo de Firebird): Microsip calculó las excepciones del agente sin editarlas y sin errores. El rastreo muestra que *Calcular nómina* sólo **lee** las excepciones (`SELECT * FROM EXCEP_EMPLEADOS` por empleado), inserta `PAGOS_NOMINA` y `PAGOS_NOMINA_DET` y al final hace `UPDATE NOMINAS SET APLICADO = 'S'` (calcular también aplica en IBS2019). Nomina.exe usa transacciones *read committed* sin espera, así que el conflicto probable fue un bloqueo sobre el renglón de la nómina o de una excepción que tenía otra ventana de Microsip abierta en edición; no depende de lo que escribe el agente. Mitigación: el agente escribe en una transacción corta, y si recibe un conflicto de bloqueo avisa en Kron "cierra las ventanas de esa nómina en Microsip y reintenta". También: caja de ahorro editada a mano y comedor (no periódico, ¿de dónde viene?).

### 13.5 Seguridad de la API local
- Sólo acepta peticiones con `Origin` del dominio de Kron (CORS restringido) y valida el `Host` (contra *DNS rebinding*); responde la cabecera de acceso a red privada que piden los navegadores.
- Toda orden lleva el código firmado por Kron; sin él sólo responde `/estado`. Además, todo lo que toca Microsip exige la sesión de Microsip del usuario.
- Operaciones cerradas: estado, nóminas abiertas, escribir un lote aprobado, avance y revertir un lote propio. Nunca ejecuta SQL recibido de fuera.

### 13.6 Pendientes antes de construir
1. `EXCEP_EMPLEADOS` tiene campos que Microsip calcula al capturar (`DIAS_HRS_PAGAR`, `DIAS_HRS_PAGAR_A7`, `DIAS_A_COT`, importes). Probar en una **copia de la base** si Microsip los recalcula al calcular la nómina o si el agente debe llenarlos. Prueba: en una copia dedicada, importar un archivo con la herramienta oficial, guardar lo que escribió y compararlo campo por campo con la inserción del agente, y luego comparar el resultado de *Calcular nómina* en ambos casos.
2. ~~Importación oficial~~ **Resuelto (ayuda de Microsip Nómina 2026)**: existe *Archivo → Importar → Excepciones* desde texto o Excel, con un formato creado en Administración del sistema → Formatos para importar/exportar. Modos: agregar, reemplazar y agregar acumulando. Sólo en nóminas ordinarias, de aguinaldo o extraordinarias **no calculadas**. Al importar, Microsip asigna los días a pagar y a cotizar, suma las incapacidades registradas (y las descuenta de las faltas), agrega el séptimo día y los conceptos periódicos, y calcula los importes de faltas y extra. Es un proceso de ventana (pide la contraseña del usuario), así que el agente no puede dispararlo: sirve como **referencia** de lo que debe escribir la inserción directa. No hay importación de documentos de vacaciones (sólo de *periodos vacacionales*); Microsip también trae *Importación de registros de asistencia* (archivos de reloj checador) y *Horas extra de control de asistencia*.
3. Generadores de llaves de Firebird que usa Microsip para estas tablas.
4. ~~Formato de `FALTAS`~~ resuelto (13.4.1). Falta confirmar para qué usa cada cliente las **horas especiales** (IBS2019 no las usa).
5. Probar la API local en Chrome, Edge y Firefox actuales (permiso de acceso a la red local).
6. Dependencias en Kron: periodos y cierre de nómina, separación de extra en dobles y triples (LFT art. 66–68) y saldo de vacaciones.

---

## 14. Vacaciones: solicitud, aprobación y saldo en Kron (fase 13, plan del 05/11/2026)

Objetivo: **Kron administra las vacaciones de punta a punta**: el empleado las pide desde la app o el portal, las aprueba quien la empresa configure (por omisión su **jefe directo** y después **Recursos Humanos**) y Kron lleva el **saldo** por aniversario. El saldo inicial se **carga una vez** (desde Microsip con el agente o desde un archivo de Excel) y a partir de ahí Kron lo mantiene. Si el cliente usa el control de vacaciones de Microsip, Kron le envía lo autorizado para que la nómina lo pague; Microsip deja de ser donde se decide. Todo el módulo es **opcional por empresa**.

### 14.1 Lo que ya existe y lo que se observó
- Kron: `permisos_laborales` con tipo `VAC` (sin saldo), aprobación de un solo paso con `permisos_laborales.autorizar`; el empleado solicita y retira mientras nadie lo revisa; lo autorizado convierte los días en `permiso` en las jornadas y la prenómina ya los exporta como vacaciones. El jefe directo ya existe en la asignación laboral (`asignaciones_laborales.jefe_empleado_id`).
- Microsip: el control de vacaciones es **opcional** en cada empresa. Cuando está activo usa `PERIODOS_VAC` (un renglón por aniversario: `FECHA_INICIAL`, `DIAS_CALC`, `DIAS`, `FECHA_CADUCIDAD`, `ESTATUS` A/C, `TIPO_PAGO_PRIMA_VACACIONAL` A = en el aniversario / P = al disfrutar), `VACACIONES` (documento: empleado, `FECHA_INICIAL`, `DIAS`, descripción, `ESTATUS` A = por pagar / P = pagado) y `USOS_PERIODOS_VAC` (días de cada aniversario que consume cada documento). Al calcular la nómina, Microsip liga el documento en `PAGOS_NOMINA_VAC` y lo pasa a `P` (probado el 04/11/2026). El agente ya escribe el documento y su uso en el lote de exportación.
- IBS2019 hoy: 2,294 de 2,298 documentos (2024–2026) se capturaron **al pagar la nómina**; ningún periodo tiene caducidad; 125 periodos activos.

### 14.2 Configuración por empresa (Configuración → Vacaciones)
- **Activar el módulo** (por omisión apagado: las vacaciones siguen como un tipo de permiso sin saldo).
- **Política**: tabla de días por antigüedad (por omisión LFT 2023: 12, 14, 16, 18 y 20 días los primeros cinco años; después +2 cada cinco años), caducidad en meses (opcional), anticipación mínima, máximo de días por solicitud, anticipo permitido (hasta N días), medios días sí/no.
- **Pasos de aprobación** (14.4).
- **Envío a Microsip** (14.6): no enviar / enviar en la prenómina / registrar el documento al autorizar.

### 14.3 Saldo: carga inicial y administración
- **Carga inicial (una vez por empresa, con fecha de corte)**:
  1. **Desde Microsip** con el agente (si tiene control de vacaciones): lee `PERIODOS_VAC` y `USOS_PERIODOS_VAC` y propone, por empleado y aniversario, días otorgados y tomados a la fecha de corte; revisión previa y aplicar (igual que la importación de empleados).
  2. **Desde Excel**: plantilla con número de empleado, aniversario (o fecha), días otorgados y días tomados (o saldo); todo o nada con errores por renglón.
  3. **Captura manual** por empleado (RH).
  Sin carga inicial, Kron calcula los aniversarios desde la fecha de alta con la tabla de la política y RH ajusta.
- **Después de la carga, Kron administra**: un comando diario crea el periodo de cada aniversario con la tabla de la política; cada solicitud autorizada consume del aniversario más antiguo con saldo y sin caducar; la caducidad (si se configura) vence lo no tomado; RH hace ajustes con motivo (quedan en la bitácora).
- `periodos_vacaciones`: un renglón por aniversario (días otorgados, caducidad, estatus, origen `carga`|`kron`|`ajuste`, clave de Microsip si vino de ahí).
- `usos_periodos_vacaciones`: qué días de qué aniversario consume cada solicitud.
- **Disponible = otorgado − disfrutado − comprometido** (pendientes y autorizadas por disfrutar). No se puede pedir más del disponible, salvo anticipo.
- **Días que cuentan**: los laborales del empleado según su turno o rotación, sin descansos ni festivos (Kron ya tiene el calendario). Al solicitar se muestra "del lunes 1 al viernes 12: 9 días hábiles, te quedan 3".

### 14.4 Aprobación configurable
- **Pasos en orden** por empresa: por omisión `jefe_directo` → `recursos_humanos`. Opciones: sólo RH, sólo jefe, o un rol como paso; cada paso obligatorio u omitible.
- **Jefe directo** = el `jefe_empleado_id` de la asignación vigente, a través de su usuario. Sin jefe, jefe sin usuario o de baja: el paso se **omite** (queda registrado) y pasa al siguiente.
- **Recursos Humanos** = quien tenga el permiso nuevo `vacaciones.autorizar` con el empleado en su ámbito.
- Nadie aprueba sus propias vacaciones; un mismo usuario no cubre dos pasos (salvo el administrador de la cuenta).
- Un rechazo en cualquier paso termina la solicitud (con comentario). RH puede **aprobar en lugar del jefe** y **registrar vacaciones ya autorizadas** sin flujo; todo queda en la bitácora.
- El empleado retira su solicitud mientras ningún paso la haya aprobado; ya autorizadas sólo las cancela RH (devuelve los días al saldo).

### 14.5 Pantallas
- **Empleado** (app y portal): saldo por aniversario (disponible, comprometido, por caducar), solicitar con calendario y días hábiles calculados, estado por paso, retirar.
- **Jefe** (app y portal): bandeja "Vacaciones por aprobar" de su equipo y calendario del equipo (quién está fuera).
- **RH**: bandeja, todas las solicitudes, saldos por empleado con ajustes, carga inicial, registrar vacaciones ya autorizadas y, si aplica, "Por registrar en Microsip".
- **Configuración → Vacaciones** (14.2).

### 14.6 Envío a Microsip (sólo si el cliente lo usa)
Kron decide y lleva el saldo; Microsip sólo recibe lo autorizado para pagarlo.
- **No enviar**: el cliente no usa Microsip o no le interesa.
- **En la prenómina** (Microsip sin control de vacaciones): la excepción lleva `DIAS_VAC`; como hoy.
- **Documento al autorizar** (Microsip con control de vacaciones): se registra `VACACIONES` (estatus `A`, "Del dd/mm/aaaa al dd/mm/aaaa", `USUARIO_AUT_CREACION = 'KRON'`) con sus `USOS_PERIODOS_VAC`, para que Microsip lo pague y su saldo coincida con el de Kron. Como el agente sólo escribe con la sesión de Microsip de RH en su PC (Kron no guarda contraseñas, decisión del 04/11/2026) y el jefe aprueba desde el celular, hay dos formas (decisión pendiente):
  - **A. RH en lote (recomendada para empezar)**: lo autorizado queda "Por registrar en Microsip" y RH lo envía desde su PC; la prenómina avisa y no exporta a quien tenga vacaciones del periodo sin registrar.
  - **B. Automático**: un usuario de Microsip dedicado a Kron con contraseña guardada cifrada (DPAPI) en la PC del agente; registra solo cada pocos minutos. Cambia la decisión del 04/11.
  - Con documento registrado, la exportación sólo pone `DIAS_VAC` y no crea otro documento; Microsip lo liga al calcular. Cancelar lo no pagado borra el documento; lo pagado se ajusta en Microsip.
  - Si el saldo de Microsip no alcanza (se desfasó del de Kron), queda con error para RH; la conciliación muestra las diferencias por empleado.

### 14.7 Datos (nombres en español)
- `politicas_vacaciones` (empresa_id único, activo, tabla_dias json, meses_caducidad, dias_anticipacion, dias_maximo_solicitud, permite_anticipo, dias_anticipo_maximo, permite_medio_dia, pasos json, envio_microsip `ninguno`|`prenomina`|`documento`, registro_microsip `lote`|`automatico`, fecha_corte).
- `periodos_vacaciones` (empresa_id, empleado_id, aniversario, fecha_inicial, dias_otorgados, fecha_caducidad, estatus, origen, clave_externa).
- `usos_periodos_vacaciones` (permiso_laboral_id, periodo_vacaciones_id, dias).
- `ajustes_vacaciones` (empleado_id, periodo_vacaciones_id, dias, motivo, usuario_id).
- `aprobaciones_permisos` (permiso_laboral_id, paso, tipo `jefe_directo`|`recursos_humanos`|`rol`, aprobador_id, estatus `pendiente`|`aprobado`|`rechazado`|`omitido`, comentario, fecha).
- En `permisos_laborales`: dias (hábiles), paso_actual, estatus_microsip (`no_aplica`|`por_registrar`|`registrado`|`error`|`cancelado`), clave_externa (`VACACIONES_ID`), mensaje_microsip.
- Permisos: `vacaciones.autorizar` (RH), `vacaciones.administrar` (carga inicial, ajustes, configuración); el jefe aprueba por la relación.
- Agente: lectura de `PERIODOS_VAC` y `USOS_PERIODOS_VAC` (carga inicial), orden `vacaciones` (registrar / cancelar) y, en el lote, usar el documento existente.

### 14.8 Fases
1. **Base**: política, saldo en Kron (aniversarios, consumo, caducidad, ajustes), carga inicial por Excel y manual, aprobación por pasos (jefe → RH), pantallas de empleado, jefe y RH, calendario del equipo. Envío a Microsip como hoy (en la prenómina).
2. **Microsip**: carga inicial desde Microsip con el agente; documento al autorizar (opción A), bandeja "Por registrar", cancelación de lo no pagado, prenómina con documento existente y conciliación de saldos. Prueba en una copia: un documento de varios días que cruza dos nóminas.
3. **Opcional**: registro automático (opción B), notificaciones (push y correo), recordatorios de caducidad y de solicitudes sin respuesta.

### 14.8.1 Estado (05/11/2026): fase 1 construida
- Decisiones tomadas: documento en Microsip por RH en lote (opción A, fase 2); jefe **y** RH obligatorios; sin anticipo; días completos; tabla de días configurable por empresa (LFT por omisión).
- API: tablas `politicas_vacaciones`, `periodos_vacaciones`, `usos_periodos_vacaciones`, `ajustes_vacaciones`, `aprobaciones_permisos` y columnas `dia`/`paso_actual` en `permisos_laborales`; `ServicioVacaciones` (saldo, días hábiles con turno y festivos, solicitud, pasos, consumo del aniversario más antiguo, cancelación, ajustes) y `ServicioCargaVacaciones` (Excel o captura, todo o nada). Rutas `empresas/{e}/vacaciones/*` (política, saldos, detalle, ajustes, aniversarios, plantilla, carga, solicitudes, aprobar, rechazar, cancelar, días) y `mi/vacaciones`, `mi/equipo/vacaciones` (jefe directo). Permisos `vacaciones.ver`, `vacaciones.autorizar`, `vacaciones.administrar`. Con el módulo activo, el flujo genérico de permisos ya no acepta vacaciones. Comando diario `vacaciones:aniversarios` (00:30).
- Reportes: **Saldo de vacaciones** y **Vacaciones del periodo** (pantalla, Excel y PDF).
- Correos (`NotificacionVacaciones`, en la cola): a quien le toca aprobar (jefe o RH del ámbito; el administrador de la cuenta sólo si no hay RH) y al empleado al avanzar, autorizarse, rechazarse o cancelarse. El correo del empleado sale de su usuario o, si no tiene, de su expediente. SMTP de Lumbyte en `.env` (ver DESPLIEGUE).
- Portal: Configuración → Vacaciones (política, tabla de días, carga inicial), Asistencia → Vacaciones (por aprobar, solicitudes, saldos, detalle por empleado con ajustes y captura) y Vacaciones del empleado (saldo, solicitud con días en vivo y, si es jefe, su equipo). 8 pruebas en `VacacionesTest`; suite 159 correctas.
- App móvil: en la pestaña Permisos, si la empresa lleva vacaciones en Kron, un selector Vacaciones | Permisos; Vacaciones muestra saldo y aniversarios, la solicitud con días hábiles calculados por Kron, el estado por paso y, si es jefe directo, aprobar o rechazar las de su equipo y quién estará fuera. Fase 1 completa; sigue la fase 2 (Microsip).

### 14.8.2 Estado (05/11/2026): fase 2 construida (agente 0.6.0)
- Política "documento" (Configuración → Vacaciones → Microsip): lo autorizado queda `por_registrar` (sin clave de Microsip, `error`); RH lo envía desde su PC en Asistencia → Vacaciones → Microsip con la orden `vacaciones`. El agente escribe `VACACIONES` (estatus A, marca `KRON_VAC`, distinta de la del lote para que la exportación no la borre) y sus `USOS_PERIODOS_VAC`, cada documento en su propia transacción; Kron guarda el `VACACIONES_ID` (`registrado`) o el motivo (`error`, se reintenta). Cancelar algo registrado lo deja `por_cancelar` y el siguiente envío lo quita si Microsip no lo ha pagado.
- Prenómina con documento: las vacaciones llevan `vacaciones_id`; el agente sólo pone `DIAS_VAC` en la excepción (verifica que el documento exista y no esté pagado) y acepta que el documento haya empezado en la semana anterior. Sin registrar: aviso y no se exporta a ese empleado.
- Carga inicial desde Microsip (orden `saldos_vacaciones`): el agente lee `PERIODOS_VAC` con lo usado de los empleados activos; el aniversario es el número de años redondeado entre el alta y el inicio del periodo (en IBS2019 185 de 213 inician justo en el aniversario). Revisión por empleado (nuevo / cambia / igual, ligados por clave de Microsip) y al aplicar: aniversarios con origen carga, lo usado como tomado antes del corte (sin contar dos veces lo que Kron ya registró) y fecha de corte = hoy.
- 3 pruebas nuevas (11 en `VacacionesTest`).
- Pendiente: probar en una copia de la base cómo paga Microsip un documento de varios días que cruza dos nóminas.

### 14.9 Decisiones pendientes
1. Documento en Microsip: **A** (RH en lote) o **B** (automático con usuario dedicado).
2. Pasos por omisión: ¿jefe **y** RH obligatorios, o basta uno?
3. ¿Anticipo (pedir más días de los que tiene)? ¿Medios días?
4. Fecha de corte de la carga inicial y si se respeta lo capturado en Microsip después de esa fecha.
5. Confirmar en Microsip dónde se activa el control de vacaciones (para validar la opción "documento al autorizar").
6. Probar cómo paga Microsip un documento que cruza dos nóminas (IBS2019 hoy usa uno por semana).
