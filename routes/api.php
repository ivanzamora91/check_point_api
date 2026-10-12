<?php

use App\Http\Controllers\Api\V1\AutenticacionController;
use App\Http\Controllers\Api\V1\Cuenta;
use App\Http\Controllers\Api\V1\Empresa;
use App\Http\Controllers\Api\V1\EmpresaController;
use App\Http\Controllers\Api\V1\Kiosco\KioscoController as DispositivoKiosco;
use App\Http\Controllers\Api\V1\Mi;
use App\Http\Controllers\Api\V1\Sistema;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('autenticacion/inicio-sesion', [AutenticacionController::class, 'iniciarSesion'])
        ->middleware('throttle:inicio-sesion');

    // Dispositivo kiosco: se vincula con un código y luego usa su propia credencial (no es un usuario).
    Route::prefix('kiosco')->name('kiosco.')->group(function () {
        Route::post('vinculacion', [DispositivoKiosco::class, 'vincular'])->middleware('throttle:inicio-sesion')->name('vinculacion');
        Route::middleware(['kiosco', 'throttle:kiosco'])->group(function () {
            Route::get('estado', [DispositivoKiosco::class, 'estado'])->name('estado');
            Route::post('checadas', [DispositivoKiosco::class, 'checar'])->name('checadas');
        });
    });

    Route::middleware('auth:sanctum')->group(function () {
        // Disponibles aunque la contraseña deba cambiarse o la cuenta esté suspendida.
        Route::get('autenticacion/yo', [AutenticacionController::class, 'yo']);
        Route::post('autenticacion/cierre-sesion', [AutenticacionController::class, 'cerrarSesion']);
        Route::put('autenticacion/contrasena', [AutenticacionController::class, 'cambiarContrasena']);

        Route::middleware(['contrasena.vigente', 'throttle:api'])->group(function () {
            // El propio empleado (app móvil): checadas y su asistencia.
            Route::middleware('cuenta.vigente')->prefix('mi')->name('mi.')->controller(Mi\AsistenciaController::class)->group(function () {
                Route::get('asistencia', 'estado')->name('asistencia');
                Route::get('checadas', 'historial')->name('checadas.index');
                Route::post('checadas', 'checar')->name('checadas.store');
                Route::post('checadas/sincronizacion', 'sincronizar')->name('checadas.sincronizacion');
            });
            Route::middleware('cuenta.vigente')->prefix('mi')->name('mi.')->controller(Mi\PermisoController::class)->group(function () {
                Route::get('permisos', 'index')->name('permisos.index');
                Route::post('permisos', 'store')->name('permisos.store');
            });
            Route::middleware('cuenta.vigente')->prefix('mi')->name('mi.')->controller(Mi\TiempoExtraController::class)->group(function () {
                Route::get('tiempo-extra', 'index')->name('tiempo-extra.index');
                Route::post('tiempo-extra', 'store')->name('tiempo-extra.store');
                Route::post('tiempo-extra/{solicitud}/cancelacion', 'cancelar')->name('tiempo-extra.cancelacion');
            });

            // Administrador de la plataforma.
            Route::middleware('tipo:sistema')->prefix('sistema')->name('sistema.')->group(function () {
                Route::get('tablero', Sistema\TableroController::class)->name('tablero');

                Route::apiResource('planes', Sistema\PlanController::class)
                    ->only(['index', 'store', 'update'])
                    ->parameters(['planes' => 'plan']);

                Route::apiResource('cuentas', Sistema\CuentaController::class)
                    ->only(['index', 'store', 'show', 'update']);
                Route::post('cuentas/{cuenta}/suscripciones', [Sistema\SuscripcionController::class, 'store'])->name('cuentas.renovacion');
                Route::post('cuentas/{cuenta}/suspension', [Sistema\EstatusCuentaController::class, 'suspender'])->name('cuentas.suspension');
                Route::post('cuentas/{cuenta}/cancelacion', [Sistema\EstatusCuentaController::class, 'cancelar'])->name('cuentas.cancelacion');
                Route::post('cuentas/{cuenta}/reactivacion', [Sistema\EstatusCuentaController::class, 'reactivar'])->name('cuentas.reactivacion');

                Route::post('usuarios/{usuario}/restablecimiento-contrasena', [Sistema\UsuarioController::class, 'restablecerContrasena'])
                    ->name('usuarios.restablecimiento');
            });

            // Administrador de la cuenta contratante.
            Route::middleware('tipo:cuenta')->prefix('cuenta')->name('cuenta.')->group(function () {
                // Visible aun con la cuenta suspendida, para saber cómo reactivarla.
                Route::get('suscripcion', Cuenta\SuscripcionController::class)->name('suscripcion');

                Route::middleware('cuenta.vigente')->group(function () {
                    Route::apiResource('empresas', Cuenta\EmpresaController::class)->only(['index', 'store', 'update']);

                    Route::get('permisos', [Cuenta\RolController::class, 'permisos'])->name('permisos');
                    Route::apiResource('roles', Cuenta\RolController::class)
                        ->except('show')
                        ->parameters(['roles' => 'rol']);

                    Route::apiResource('usuarios', Cuenta\UsuarioController::class)->except('destroy');

                    // Consolidado del grupo.
                    Route::get('tablero', Cuenta\TableroController::class)->name('tablero');
                    Route::get('reportes', [Cuenta\ReporteController::class, 'index'])->name('reportes.index');
                    Route::get('reportes/{clave}', [Cuenta\ReporteController::class, 'mostrar'])->name('reportes.mostrar');
                    Route::get('reportes/{clave}/{formato}', [Cuenta\ReporteController::class, 'descargar'])
                        ->whereIn('formato', ['excel', 'pdf'])->name('reportes.descargar');
                    Route::post('usuarios/{usuario}/restablecimiento-contrasena', [Cuenta\UsuarioController::class, 'restablecerContrasena'])
                        ->name('usuarios.restablecimiento');
                });
            });

            // Operación de cada empresa (permisos por rol y ámbito).
            Route::middleware('cuenta.vigente')->group(function () {
                Route::get('empresas', [EmpresaController::class, 'index']);

                Route::middleware('acceso.empresa')
                    ->prefix('empresas/{empresa}')
                    ->name('empresa.')
                    ->scopeBindings()
                    ->group(function () {
                        Route::get('/', [EmpresaController::class, 'show'])->middleware('can:empresas.ver,empresa')->name('show');

                        foreach ([
                            'divisiones' => [Empresa\DivisionController::class, 'division'],
                            'departamentos' => [Empresa\DepartamentoController::class, 'departamento'],
                            'puestos' => [Empresa\PuestoController::class, 'puesto'],
                        ] as $recurso => [$controlador, $parametro]) {
                            Route::get($recurso, [$controlador, 'index'])
                                ->middleware('can:organizacion.ver,empresa')->name("{$recurso}.index");
                            Route::post($recurso, [$controlador, 'store'])
                                ->middleware('can:organizacion.gestionar,empresa')->name("{$recurso}.store");
                            Route::put("{$recurso}/{{$parametro}}", [$controlador, 'update'])
                                ->middleware('can:organizacion.gestionar,empresa')->name("{$recurso}.update");
                            Route::delete("{$recurso}/{{$parametro}}", [$controlador, 'destroy'])
                                ->middleware('can:organizacion.gestionar,empresa')->name("{$recurso}.destroy");
                        }

                        Route::get('empleados', [Empresa\EmpleadoController::class, 'index'])
                            ->middleware('can:empleados.ver,empresa')->name('empleados.index');
                        Route::post('empleados', [Empresa\EmpleadoController::class, 'store'])
                            ->middleware('can:empleados.crear,empresa')->name('empleados.store');
                        Route::get('empleados/plantilla-importacion', [Empresa\ImportacionEmpleadosController::class, 'plantilla'])
                            ->middleware('can:empleados.importar,empresa')->name('empleados.plantilla');
                        Route::post('empleados/importacion', [Empresa\ImportacionEmpleadosController::class, 'store'])
                            ->middleware('can:empleados.importar,empresa')->name('empleados.importacion');
                        Route::get('empleados/{empleado}', [Empresa\EmpleadoController::class, 'show'])
                            ->middleware('can:empleados.ver,empresa')->name('empleados.show');
                        Route::put('empleados/{empleado}', [Empresa\EmpleadoController::class, 'update'])
                            ->middleware('can:empleados.editar,empresa')->name('empleados.update');
                        Route::post('empleados/{empleado}/baja', [Empresa\MovimientoEmpleadoController::class, 'baja'])
                            ->middleware('can:empleados.baja,empresa')->name('empleados.baja');
                        Route::post('empleados/{empleado}/reingreso', [Empresa\MovimientoEmpleadoController::class, 'reingreso'])
                            ->middleware('can:empleados.baja,empresa')->name('empleados.reingreso');
                        Route::post('empleados/{empleado}/asignaciones', [Empresa\MovimientoEmpleadoController::class, 'asignacion'])
                            ->middleware('can:empleados.editar,empresa')->name('empleados.asignacion');
                        Route::post('empleados/{empleado}/credencial', [Empresa\CredencialesController::class, 'individual'])
                            ->middleware('can:credenciales.generar,empresa')->name('empleados.credencial');

                        // Políticas de checada y ubicaciones.
                        Route::get('ubicaciones', [Empresa\UbicacionController::class, 'index'])
                            ->middleware('can:politicas.ver,empresa')->name('ubicaciones.index');
                        Route::middleware('can:ubicaciones.gestionar,empresa')->group(function () {
                            Route::post('ubicaciones', [Empresa\UbicacionController::class, 'store'])->name('ubicaciones.store');
                            Route::put('ubicaciones/{ubicacion}', [Empresa\UbicacionController::class, 'update'])->name('ubicaciones.update');
                            Route::delete('ubicaciones/{ubicacion}', [Empresa\UbicacionController::class, 'destroy'])->name('ubicaciones.destroy');
                        });

                        Route::get('politicas', [Empresa\PoliticaController::class, 'index'])
                            ->middleware('can:politicas.ver,empresa')->name('politicas.index');
                        Route::middleware('can:politicas.gestionar,empresa')->group(function () {
                            Route::post('politicas', [Empresa\PoliticaController::class, 'store'])->name('politicas.store');
                            Route::put('politicas/{politica}', [Empresa\PoliticaController::class, 'update'])->name('politicas.update');
                            Route::delete('politicas/{politica}', [Empresa\PoliticaController::class, 'destroy'])->name('politicas.destroy');
                        });
                        Route::get('empleados/{empleado}/politica-efectiva', [Empresa\PoliticaController::class, 'efectiva'])
                            ->middleware('can:empleados.ver,empresa')->name('empleados.politica');

                        // Turnos, rotaciones y calendario.
                        Route::get('turnos', [Empresa\TurnoController::class, 'index'])
                            ->middleware('can:turnos.ver,empresa')->name('turnos.index');
                        Route::get('rotaciones', [Empresa\RotacionController::class, 'index'])
                            ->middleware('can:turnos.ver,empresa')->name('rotaciones.index');
                        Route::middleware('can:turnos.gestionar,empresa')->group(function () {
                            Route::post('turnos', [Empresa\TurnoController::class, 'store'])->name('turnos.store');
                            Route::put('turnos/{turno}', [Empresa\TurnoController::class, 'update'])->name('turnos.update');
                            Route::delete('turnos/{turno}', [Empresa\TurnoController::class, 'destroy'])->name('turnos.destroy');
                            Route::post('rotaciones', [Empresa\RotacionController::class, 'store'])->name('rotaciones.store');
                            Route::put('rotaciones/{rotacion}', [Empresa\RotacionController::class, 'update'])->name('rotaciones.update');
                            Route::delete('rotaciones/{rotacion}', [Empresa\RotacionController::class, 'destroy'])->name('rotaciones.destroy');
                            Route::post('festivos', [Empresa\CalendarioController::class, 'guardarFestivo'])->name('festivos.store');
                            Route::post('festivos/oficiales', [Empresa\CalendarioController::class, 'festivosOficiales'])->name('festivos.oficiales');
                            Route::delete('festivos/{festivo}', [Empresa\CalendarioController::class, 'eliminarFestivo'])->name('festivos.destroy');
                        });
                        Route::middleware('can:turnos.ver,empresa')->group(function () {
                            Route::get('festivos', [Empresa\CalendarioController::class, 'festivos'])->name('festivos.index');
                            Route::get('excepciones', [Empresa\CalendarioController::class, 'excepciones'])->name('excepciones.index');
                            Route::get('empleados/{empleado}/turnos', [Empresa\AsignacionTurnoController::class, 'index'])->name('empleados.turnos');
                            Route::get('empleados/{empleado}/calendario', [Empresa\AsignacionTurnoController::class, 'calendario'])->name('empleados.calendario');
                        });
                        Route::middleware('can:turnos.asignar,empresa')->group(function () {
                            Route::post('empleados/{empleado}/turnos', [Empresa\AsignacionTurnoController::class, 'store'])->name('empleados.turnos.store');
                            Route::post('asignaciones-turno', [Empresa\AsignacionTurnoController::class, 'masiva'])->name('asignaciones-turno.masiva');
                            Route::post('excepciones', [Empresa\CalendarioController::class, 'guardarExcepcion'])->name('excepciones.store');
                            Route::delete('excepciones/{excepcion}', [Empresa\CalendarioController::class, 'eliminarExcepcion'])->name('excepciones.destroy');
                        });

                        // Checadas: consulta, revisión de pendientes, anulación y captura manual.
                        Route::get('eventos-asistencia', [Empresa\EventoAsistenciaController::class, 'index'])
                            ->middleware('can:asistencia.ver,empresa')->name('eventos.index');
                        Route::middleware('can:asistencia.corregir,empresa')->group(function () {
                            Route::post('eventos-asistencia', [Empresa\EventoAsistenciaController::class, 'store'])->name('eventos.store');
                            Route::post('eventos-asistencia/{evento}/revision', [Empresa\EventoAsistenciaController::class, 'revisar'])->name('eventos.revision');
                            Route::post('eventos-asistencia/{evento}/anulacion', [Empresa\EventoAsistenciaController::class, 'anular'])->name('eventos.anulacion');
                        });

                        // Motor de cálculo: jornadas, corridas, incidencias y permisos laborales.
                        Route::middleware('can:asistencia.ver,empresa')->group(function () {
                            Route::get('jornadas', [Empresa\JornadaController::class, 'index'])->name('jornadas.index');
                            Route::get('jornadas/{jornada}', [Empresa\JornadaController::class, 'show'])->name('jornadas.show');
                            Route::get('empleados/{empleado}/jornadas', [Empresa\JornadaController::class, 'empleado'])->name('empleados.jornadas');
                        });
                        Route::middleware('can:asistencia.calcular,empresa')->group(function () {
                            Route::get('calculos', [Empresa\CalculoController::class, 'index'])->name('calculos.index');
                            Route::post('calculos', [Empresa\CalculoController::class, 'store'])->name('calculos.store');
                        });
                        Route::get('incidencias', [Empresa\IncidenciaController::class, 'index'])
                            ->middleware('can:incidencias.ver,empresa')->name('incidencias.index');
                        Route::post('incidencias/{incidencia}/resolucion', [Empresa\IncidenciaController::class, 'resolver'])
                            ->middleware('can:incidencias.gestionar,empresa')->name('incidencias.resolucion');
                        Route::middleware('can:permisos_laborales.autorizar,empresa')->controller(Empresa\PermisoLaboralController::class)->group(function () {
                            Route::get('tipos-permisos', 'tipos')->name('tipos-permisos.index');
                            Route::post('tipos-permisos', 'guardarTipo')->name('tipos-permisos.store');
                            Route::put('tipos-permisos/{tipo}', 'guardarTipo')->name('tipos-permisos.update');
                            Route::get('permisos-laborales', 'index')->name('permisos-laborales.index');
                            Route::post('permisos-laborales', 'store')->name('permisos-laborales.store');
                            Route::post('permisos-laborales/{permiso}/decision', 'decidir')->name('permisos-laborales.decision');
                            Route::post('permisos-laborales/{permiso}/cancelacion', 'cancelar')->name('permisos-laborales.cancelacion');
                        });

                        // Tiempo extra: solicitar (empleado o supervisor) y autorizar (otra persona).
                        Route::get('tiempo-extra', [Empresa\TiempoExtraController::class, 'index'])
                            ->middleware('can:tiempo_extra.ver,empresa')->name('tiempo-extra.index');
                        Route::middleware('can:tiempo_extra.solicitar,empresa')->group(function () {
                            Route::get('tiempo-extra/candidatas', [Empresa\TiempoExtraController::class, 'candidatas'])->name('tiempo-extra.candidatas');
                            Route::post('tiempo-extra', [Empresa\TiempoExtraController::class, 'store'])->name('tiempo-extra.store');
                            Route::post('tiempo-extra/{solicitud}/cancelacion', [Empresa\TiempoExtraController::class, 'cancelar'])->name('tiempo-extra.cancelacion');
                        });
                        Route::post('tiempo-extra/{solicitud}/revision', [Empresa\TiempoExtraController::class, 'revisar'])
                            ->middleware('can:tiempo_extra.autorizar,empresa')->name('tiempo-extra.revision');

                        // Reconocimiento facial y kioscos.
                        Route::middleware('can:facial.enrolar,empresa')->controller(Empresa\PerfilFacialController::class)->group(function () {
                            Route::get('empleados/{empleado}/perfil-facial', 'show')->name('empleados.perfil-facial');
                            Route::post('empleados/{empleado}/perfil-facial', 'store')->name('empleados.perfil-facial.store');
                            Route::delete('empleados/{empleado}/perfil-facial', 'destroy')->name('empleados.perfil-facial.destroy');
                        });
                        Route::middleware('can:kioscos.gestionar,empresa')->controller(Empresa\KioscoController::class)->group(function () {
                            Route::get('kioscos', 'index')->name('kioscos.index');
                            Route::post('kioscos', 'store')->name('kioscos.store');
                            Route::put('kioscos/{kiosco}', 'update')->name('kioscos.update');
                            Route::post('kioscos/{kiosco}/codigo', 'codigo')->name('kioscos.codigo');
                        });

                        // Tablero y reportes (con el ámbito del usuario).
                        Route::get('tablero', Empresa\TableroController::class)
                            ->middleware('can:asistencia.ver,empresa')->name('tablero');
                        Route::middleware('can:reportes.ver,empresa')->controller(Empresa\ReporteController::class)->group(function () {
                            Route::get('reportes', 'index')->name('reportes.index');
                            Route::get('reportes/{clave}', 'mostrar')->name('reportes.mostrar');
                            Route::get('reportes/{clave}/{formato}', 'descargar')->whereIn('formato', ['excel', 'pdf'])->name('reportes.descargar');
                        });

                        Route::middleware('can:credenciales.generar,empresa')
                            ->prefix('lotes-credenciales')
                            ->name('lotes-credenciales.')
                            ->controller(Empresa\CredencialesController::class)
                            ->group(function () {
                                Route::get('/', 'index')->name('index');
                                Route::post('/', 'store')->name('store');
                                Route::get('{lote}', 'show')->name('show');
                                Route::get('{lote}/pdf', 'pdf')->name('pdf');
                                Route::get('{lote}/excel', 'excel')->name('excel');
                            });
                    });
            });
        });
    });
});
