# Criterios de aceptación

Cada criterio indica cómo se comprueba: **[A]** prueba automática (`php artisan test`, archivo en `tests/Feature`), **[M]** verificación manual en el piloto. Estado al cierre de la fase 10: todas las pruebas automáticas pasan (120 + 4 del motor facial con FFI + 1 de carga).

## Plataforma y cuentas
| # | Criterio | Cómo |
|---|---|---|
| 1 | El administrador del sistema da de alta cuentas con plan, vigencia y administrador; registra renovaciones sin huecos ni traslapes. | [A] `SuscripcionesTest` |
| 2 | Al vencer la suscripción la cuenta pasa a gracia y luego a suspendida; suspendida, nadie opera (app, web, kiosco) salvo el administrador de cuenta, que ve su estado. | [A] `SuscripcionesTest`, `AutenticacionTest`, `FacialKioscoTest` |
| 3 | Una cuenta no rebasa los límites de empresas y empleados de su plan (en todo el grupo). | [A] `SuscripcionesTest`, `EmpleadosTest` · las altas simultáneas se serializan con un bloqueo de la cuenta (sin prueba automática de concurrencia) |
| 4 | Ningún usuario ve ni modifica datos de otra cuenta, de otra empresa por rutas cruzadas, ni fuera de su ámbito de división/departamento. | [A] `AislamientoTest` (recorre todas las rutas de empresa), `PermisosTest` |

## Empleados y acceso
| # | Criterio | Cómo |
|---|---|---|
| 5 | El número de empleado es único por empresa (incluye bajas) y no cambia. | [A] `EmpleadosTest` |
| 6 | Alta, baja y reingreso conservan el historial; una baja corta el acceso de inmediato. | [A] `EmpleadosTest` |
| 7 | La importación de Excel valida todo antes de guardar y reporta errores por fila. | [A] `ImportacionEmpleadosTest` |
| 8 | Las credenciales se generan masivamente (código `CLAVE-NÚMERO` + contraseña sencilla), se descargan en PDF/Excel y la contraseña desaparece a las 48 h. | [A] `CredencialesTest` |
| 9 | Los tokens de sesión vencen (30 días) y se bloquea el acceso tras intentos fallidos. | [A] `AislamientoTest`, `AutenticacionTest` |

## Políticas, turnos y calendario
| # | Criterio | Cómo |
|---|---|---|
| 10 | Las políticas heredan campo por campo (empleado → puesto → departamento → empresa); nadie relaja la prueba de vida ni la precisión GPS; los cambios rigen desde una fecha y no alteran el pasado. | [A] `PoliticasTest` |
| 11 | Turnos fijos, nocturnos y rotaciones (por semana y por día) generan el calendario correcto; festivos y excepciones aplican con su prioridad. | [A] `TurnosTest` |

## Checadas
| # | Criterio | Cómo |
|---|---|---|
| 12 | Una checada repetida (misma clave) no se duplica; la secuencia entrada → comida → salida se respeta. | [A] `ChecadasTest` |
| 13 | GPS: se rechaza fuera de la geocerca o con precisión insuficiente, con mensaje claro. | [A] `ChecadasTest` · [M] en sitio con teléfonos reales |
| 14 | Sin conexión: la checada se guarda en el teléfono y se envía al volver la señal; lo dudoso queda en revisión. | [A] `ChecadasTest` · [M] modo avión en el piloto |
| 15 | Recursos humanos acepta/rechaza pendientes, anula y corrige con historial (nunca se borra una checada). | [A] `ChecadasTest` |

## Cálculo, incidencias, permisos y tiempo extra
| # | Criterio | Cómo |
|---|---|---|
| 16 | El cálculo da horas, retardos, salidas anticipadas, extra y estado por día, incluido el turno nocturno y la comida según la política. | [A] `CalculoAsistenciaTest` |
| 17 | Sólo hay falta si el día laboral terminó sin checadas, sin permiso autorizado y sin checadas en revisión. | [A] `CalculoAsistenciaTest` |
| 18 | Recalcular guarda historial y respeta lo que justificó una persona. | [A] `CalculoAsistenciaTest` |
| 19 | El tiempo extra se calcula, se solicita y lo autoriza otra persona (total, parcial o rechazo). | [A] `TiempoExtraTest` |

## Reconocimiento facial y kiosco
| # | Criterio | Cómo |
|---|---|---|
| 20 | El rostro se registra sólo con el consentimiento del empleado; se guardan plantillas cifradas, nunca fotos, y se borran al revocar. | [A] `FacialKioscoTest` |
| 21 | La verificación en la app y la identificación en kiosco aceptan a la persona correcta y rechazan a otras; con prueba de vida exigen girar la cabeza. | [A] `FacialKioscoTest` (motor simulado), `ReconocimientoFacialTest` (motor real) · [M] **calibrar el umbral con fotos reales antes de producción** |
| 22 | Un kiosco se vincula con un código de un solo uso y deja de funcionar al desactivarlo. | [A] `FacialKioscoTest` |

## Reportes y tableros
| # | Criterio | Cómo |
|---|---|---|
| 23 | Los 9 reportes respetan ámbito y filtros y se exportan a Excel y PDF; el consolidado de cuenta suma todas las empresas. | [A] `ReportesTest` |
| 24 | Rendimiento con 500 empleados y un mes: cierre diario < 60 s, reportes en pantalla < 1 s, tablero < 1 s, identificación en kiosco < 1 s. | [A] `CargaTest` (`--group=carga`) |

## Pendientes para dar por cerrado el producto
- [M] Calibrar `FACIAL_UMBRAL_COINCIDENCIA` con 3–5 fotos por persona de al menos 8–10 personas (`php -d extension=ffi artisan facial:evaluar storage/app/pruebas_facial/reales`).
- [M] Piloto de dos a cuatro semanas con un cliente (ver `PILOTO.md`).
- [M] Pruebas en teléfonos Android e iOS reales (GPS, cámara, modo avión) y en la tableta del kiosco.
