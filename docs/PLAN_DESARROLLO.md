# Check Point — Plan de desarrollo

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
| 7. Horas extra | Completa. Tres pasos separados: el motor calcula el extra, el empleado (móvil) o su supervisor (web) lo solicita —hasta lo calculado, dentro de 30 días y una solicitud activa por día— y otra persona con `tiempo_extra.autorizar` lo autoriza total, parcialmente (con minutos y comentario) o lo rechaza. Nadie autoriza su propio extra ni lo que él mismo solicitó (salvo el administrador de la cuenta). Lo autorizado queda en `jornadas.minuto_extra_autorizado`; si un recálculo baja el extra, lo autorizado se ajusta al nuevo cálculo. El solicitante puede retirar una solicitud pendiente. Permiso nuevo `tiempo_extra.solicitar` (supervisor, recursos humanos y empleado). Web: Asistencia → Tiempo extra (pendientes por autorizar, historial y días con extra sin solicitar); Jornadas muestran lo autorizado. Móvil: pantalla Mi tiempo extra. 101 pruebas de API |
| 8. Reconocimiento facial y kiosco | Completa salvo calibración con fotos reales y Octane. API: registro del rostro por Recursos Humanos (3 a 5 fotos de la misma persona, aceptación del aviso de privacidad con versión y fecha, rechazo si el rostro ya está registrado para otro empleado); sólo se guardan plantillas cifradas con llave dedicada (`FACIAL_LLAVE`) y se borran al revocar; verificación 1:1 en la app (métodos facial y facial + GPS, siempre en línea) e identificación 1:N en kioscos (umbral y margen sobre el segundo candidato); prueba de vida por reto: entre 3 capturas la cabeza debe girar (posición de la nariz respecto a los ojos; una foto impresa no cambia esa proporción), exigida según la política; cada intento queda en `verificaciones_faciales` (sin imágenes) y la checada se liga a su verificación. Kioscos: alta con código de vinculación de un solo uso (24 h), credencial de dispositivo propia, ubicación fija, desactivación inmediata; botón Comida que resuelve salida o regreso. Web: Configuración → Kioscos, tarjeta Reconocimiento facial en el expediente (cámara del navegador o fotos, consentimiento, revocación, últimos intentos) y la pantalla de kiosco (`/kiosco`, cámara, reloj y reto). Móvil: checada con rostro (cámara frontal, 1 o 3 fotos). 106 pruebas de API + 4 del motor real con FFI |
| 9. Reportes y tableros | Completa. Los 9 reportes del contexto (asistencia diaria, concentrado, retardos, faltas y ausencias, jornadas incompletas, tiempo extra, incidencias, auditoría y registros de checada) en `app/Reportes`, con filtros de periodo (hasta un año), división, departamento, puesto, empleado, turno y tipo/estado de incidencia, siempre dentro del ámbito del usuario (auditoría exige `auditoria.ver`). La misma salida se ve en pantalla (hasta 1,000 filas), en Excel (hasta 50,000, horas como texto) y en PDF (hasta 3,000, horizontal si hay muchas columnas). Consolidado de la cuenta: los mismos reportes con columna Empresa, filtrables por empresa. Tableros: por empresa (hoy en tiempo real desde las checadas, cierre de ayer, pendientes por atender con enlaces, tendencia de 14 días y retardos más frecuentes) y del grupo en el inicio del administrador de cuenta (totales y una fila por empresa). Web: menú Tablero y Reportes (de la empresa y del grupo); descargas a través del servidor web. 113 pruebas de API |
| 10. Estabilización y salida | Parte técnica completa; faltan el piloto, la calibración facial con fotos reales y la publicación en tiendas (requieren al cliente y las cuentas de Apple/Google). Seguridad: tokens con vencimiento (30 días) y purga diaria, encabezados de seguridad en API y web, pruebas de aislamiento que recorren todas las rutas de empresa con un usuario de otra cuenta, rutas cruzadas entre empresas, ámbito, empleado y kiosco con cuenta suspendida; sin vulnerabilidades conocidas en dependencias de API y web (las del móvil son de herramientas de compilación de Expo). Carga: prueba con 500 empleados y un mes de checadas (`--group=carga`); se optimizó el motor (la política se resuelve una vez por corrida: recálculo del mes de 269 s a 140 s) y los reportes grandes (cursor en vez de paginación: 31 s → 24 s en 14,000 filas a Excel). Salida: build de producción del web, cachés de la API, perfiles de EAS (`eas.json`) con permisos mínimos, y documentos `DESPLIEGUE.md`, `CRITERIOS_ACEPTACION.md` y `PILOTO.md`. 120 pruebas de API |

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

> **Fuera de alcance**: cobranza, precios, pagos, pasarela y facturación se manejan en otro proceso. Check Point sólo controla la **vigencia**: el administrador del sistema registra la renovación (nueva fecha de vencimiento) cuando cobranza la confirma.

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
| **Administrador del sistema** | Equipo IBS | Toda la plataforma | Alta de cuentas y su administrador; catálogo de planes (límites); registro de renovaciones; suspender/reactivar; métricas globales (cuentas activas, por vencer, empleados totales); bitácora global; soporte con "ver como" auditado |
| **Administrador de cuenta** (el que paga) | Cliente | Su cuenta y todas sus empresas | Crear/editar empresas dentro del límite del plan; usuarios y roles de su cuenta; ver plan, vigencia e historial de renovaciones; reportes consolidados del grupo |
| **Administrador de empresa** | Cliente | Empresas asignadas | Organización, empleados, políticas, turnos, kioscos, credenciales |
| **Recursos humanos** | Cliente | Empresas asignadas | Empleados, incidencias, permisos, correcciones, reportes |
| **Supervisor** | Cliente | Divisiones / departamentos asignados | Consultar asistencia de su área, revisar incidencias |
| **Autorizador de horas extra** | Cliente | Ámbito asignado | Revisar y aprobar/rechazar tiempo extra |
| **Empleado** | Cliente | Él mismo | Checar, ver su historial, solicitar permisos |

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
  - Prueba de vida (pendiente, fase 8): el proyecto *Silent-Face-Anti-Spoofing* (MiniFASNet, Apache 2.0) sólo publica pesos de PyTorch; no hay un ONNX oficial. Opciones: (a) **reto activo sin modelo extra**: el cliente envía 3–5 cuadros mientras el empleado gira la cabeza y la API verifica con los puntos de YuNet que el giro ocurrió y que es la misma persona en todos; (b) convertir MiniFASNet a ONNX una sola vez (paso fuera del sistema) para prueba pasiva. Recomendación: empezar con (a).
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
  - Inicio: estado de la jornada de hoy, turno, botón de checada que muestra sólo los métodos permitidos por la política efectiva (botón, GPS, facial, facial + GPS).
  - Captura facial guiada (cuando aplique) y validación GPS con mensaje claro si está fuera de la geocerca.
  - Historial de checadas y jornadas; incidencias propias.
  - Solicitud de permisos.
  - Perfil / cerrar sesión.
  - Pantallas de estado: cuenta suspendida, empleado dado de baja, sin conexión.
- **Fuera de línea**: cada checada lleva `clave_idempotencia` (UUID generado en el dispositivo) y la hora del dispositivo; si no hay red se encola y se sincroniza después. El servidor registra ambas horas y decide (aceptar / pendiente de revisión) según política. Facial requiere conexión.
- Fase posterior: vista de supervisor (aprobaciones rápidas).

## 9. Aplicación web (Next.js)

- **Stack**: Next.js App Router, TypeScript, Tailwind + shadcn/ui, TanStack Query y TanStack Table, react-hook-form + zod, autenticación BFF con cookie `httpOnly` y `middleware.ts` para proteger rutas.
- **Áreas**:
  - `/sistema` — administrador del sistema: cuentas, planes, renovaciones, suspensión/reactivación, tablero global.
  - `/cuenta` — administrador de cuenta: empresas, usuarios y roles, vigencia de la suscripción, reportes consolidados.
  - `/empresas/[empresa]/…` — organización, empleados (alta/baja, importación, credenciales masivas), políticas, ubicaciones y geocercas (mapa), turnos y rotaciones, calendario, kioscos, incidencias, permisos, correcciones, horas extra, reportes, auditoría.
  - `/mi-asistencia` — portal del empleado (consulta y checada web si su política lo permite).
  - `/kiosco` — pantalla completa, sin menú, autenticada con token de dispositivo; sólo reconocimiento facial.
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
| Cobros, precios y pasarela | Fuera del alcance de Check Point; el sistema sólo controla la vigencia de la suscripción (sección 3) |

### Pendientes
1. **Duración del periodo de gracia** y si en estatus `en_gracia` los empleados deben ver algún aviso.
2. **Traslado de un empleado entre empresas del mismo grupo**: propuesta = baja en una y alta en la otra (nuevo número), con referencia opcional entre ambos registros.
3. **Checada desde web** para empleados: ¿se permite o sólo móvil y kiosco?
4. **Catálogo definitivo** de incidencias, permisos y reglas de horas extra (quién autoriza y desde cuándo un tiempo adicional es candidato).
