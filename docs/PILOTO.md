# Guía del piloto

Objetivo: operar Check Point con un cliente real durante **2 a 4 semanas**, en paralelo con su método actual, para validar exactitud, usabilidad y operación antes de vender.

## Perfil del cliente ideal
- Una o dos empresas, 30 a 150 empleados, al menos un departamento con turno nocturno o rotativo.
- Alguien de Recursos Humanos con tiempo para revisar diario la primera semana.
- Un método actual (reloj checador, lista) contra el cual comparar.

## Antes de empezar (semana 0)
1. Desplegar en un servidor de pruebas con HTTPS (`DESPLIEGUE.md`) y generar la app de *preview* (APK) con la URL de ese servidor.
2. Crear la cuenta, sus empresas y al administrador de cuenta.
3. Importar empleados desde Excel (plantilla del sistema) y revisar el reporte de errores.
4. Configurar turnos, rotaciones, calendario (cargar festivos oficiales) y la política de checada (métodos, ubicaciones con su radio, comida).
5. Generar credenciales por lote, imprimir las tarjetas y entregarlas; pedir el cambio de contraseña al primer ingreso.
6. Si usarán reconocimiento facial: leer el aviso de privacidad a cada empleado, registrar su rostro con su consentimiento y **calibrar el umbral** con fotos reales.
7. Si habrá kiosco: dar de alta el kiosco con su ubicación, vincular la tableta con el código y probar con tres personas.

## Durante el piloto
- **Diario (RH, 10 minutos):** tablero → checadas en revisión, incidencias abiertas, permisos y tiempo extra por autorizar.
- **Semanal:** comparar el reporte *Concentrado de asistencia* contra el método actual; anotar cada diferencia y su causa (checada olvidada, regla de comida, turno mal configurado, error del sistema).

| Métrica | Meta |
|---|---|
| Empleados que checan con la app o el kiosco | ≥ 95 % al final de la primera semana |
| Checadas rechazadas por GPS o rostro que eran legítimas | < 2 % |
| Checadas que terminan en revisión | < 5 % después de la primera semana |
| Diferencias contra el método actual atribuibles al sistema | 0 sin explicar |
| Tiempo de RH en revisión diaria | ≤ 15 min |

## Qué observar
- Precisión del GPS en el sitio (interiores, sótanos); ajustar el radio de la ubicación o la precisión máxima de la política.
- Teléfonos sin datos: cuántas checadas llegan sin conexión y con qué retraso.
- Kiosco: tiempo por persona en hora pico, errores de identificación y si la prueba de vida se entiende.
- Comprensión de la app: dudas frecuentes de los empleados.

## Cierre
- Reunión con el cliente: métricas, diferencias, ajustes hechos y lo pendiente.
- Decidir: pasar a producción, extender el piloto o corregir antes.
- Documentar los ajustes de configuración que resultaron útiles como valores iniciales para los siguientes clientes.
