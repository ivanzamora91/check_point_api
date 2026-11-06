<?php

namespace App\Support;

/**
 * Fuente única de los permisos del sistema y de los roles plantilla.
 * El seeder sincroniza la base de datos contra este catálogo.
 */
final class CatalogoPermisos
{
    /** @var array<string, array<string, string>> modulo => [clave => descripcion] */
    public const PERMISOS = [
        'organizacion' => [
            'empresas.ver' => 'Consultar datos de la empresa',
            'empresas.editar' => 'Editar datos de la empresa',
            'organizacion.ver' => 'Consultar divisiones, departamentos y puestos',
            'organizacion.gestionar' => 'Crear y editar divisiones, departamentos y puestos',
        ],
        'empleados' => [
            'empleados.ver' => 'Consultar empleados',
            'empleados.crear' => 'Dar de alta empleados',
            'empleados.editar' => 'Editar empleados',
            'empleados.baja' => 'Dar de baja y reingresar empleados',
            'empleados.importar' => 'Importar empleados de forma masiva',
            'credenciales.generar' => 'Generar y restablecer credenciales de empleados',
        ],
        'seguridad' => [
            'usuarios.ver' => 'Consultar usuarios',
            'usuarios.gestionar' => 'Crear, editar y desactivar usuarios',
            'roles.gestionar' => 'Crear y editar roles',
            'auditoria.ver' => 'Consultar la bitácora de auditoría',
        ],
        'configuracion' => [
            'politicas.ver' => 'Consultar políticas de checada',
            'politicas.gestionar' => 'Configurar políticas de checada y reglas de comida',
            'ubicaciones.gestionar' => 'Configurar ubicaciones y geocercas',
            'turnos.ver' => 'Consultar turnos y calendarios',
            'turnos.gestionar' => 'Configurar turnos, rotaciones y calendarios',
            'turnos.asignar' => 'Asignar turnos y excepciones de calendario a empleados',
            'kioscos.gestionar' => 'Configurar kioscos',
            'facial.enrolar' => 'Registrar perfiles faciales',
        ],
        'asistencia' => [
            'asistencia.checar' => 'Registrar su propia asistencia',
            'asistencia.propia' => 'Consultar su propia asistencia',
            'asistencia.ver' => 'Consultar la asistencia de su ámbito',
            'asistencia.corregir' => 'Registrar correcciones de asistencia',
            'asistencia.calcular' => 'Ejecutar el cálculo de asistencia',
            'incidencias.ver' => 'Consultar incidencias',
            'incidencias.gestionar' => 'Justificar y resolver incidencias',
            'permisos_laborales.solicitar' => 'Solicitar permisos laborales propios',
            'permisos_laborales.autorizar' => 'Autorizar permisos laborales',
            'tiempo_extra.ver' => 'Consultar tiempo extra',
            'tiempo_extra.solicitar' => 'Solicitar tiempo extra (propio o de su ámbito)',
            'tiempo_extra.autorizar' => 'Autorizar o rechazar tiempo extra',
        ],
        'vacaciones' => [
            'vacaciones.ver' => 'Consultar solicitudes y saldos de vacaciones de su ámbito',
            'vacaciones.autorizar' => 'Aprobar vacaciones como Recursos Humanos (o en lugar del jefe directo)',
            'vacaciones.administrar' => 'Configurar vacaciones, cargar y ajustar saldos y registrar vacaciones',
        ],
        'reportes' => [
            'reportes.ver' => 'Consultar y exportar reportes',
        ],
        'integracion' => [
            'integracion.administrar' => 'Vincular y desactivar el agente de Microsip',
            'microsip.exportar' => 'Exportar incidencias a Microsip Nómina',
        ],
    ];

    /** @var array<string, array{nombre: string, descripcion: string, permisos: list<string>|'*'}> */
    public const ROLES = [
        'administrador_empresa' => [
            'nombre' => 'Administrador de empresa',
            'descripcion' => 'Administración completa de las empresas asignadas',
            'permisos' => '*',
        ],
        'recursos_humanos' => [
            'nombre' => 'Recursos humanos',
            'descripcion' => 'Empleados, incidencias, permisos, correcciones y reportes',
            'permisos' => [
                'empresas.ver', 'organizacion.ver', 'organizacion.gestionar',
                'empleados.ver', 'empleados.crear', 'empleados.editar', 'empleados.baja', 'empleados.importar',
                'credenciales.generar', 'politicas.ver', 'turnos.ver', 'turnos.asignar', 'facial.enrolar',
                'asistencia.ver', 'asistencia.corregir', 'asistencia.calcular',
                'incidencias.ver', 'incidencias.gestionar', 'permisos_laborales.autorizar',
                'tiempo_extra.ver', 'tiempo_extra.solicitar', 'reportes.ver', 'microsip.exportar',
                'vacaciones.ver', 'vacaciones.autorizar', 'vacaciones.administrar',
            ],
        ],
        'supervisor' => [
            'nombre' => 'Supervisor',
            'descripcion' => 'Consulta de asistencia e incidencias de su área',
            'permisos' => [
                'empresas.ver', 'organizacion.ver', 'empleados.ver', 'turnos.ver',
                'asistencia.ver', 'incidencias.ver', 'incidencias.gestionar',
                'permisos_laborales.autorizar', 'tiempo_extra.ver', 'tiempo_extra.solicitar', 'reportes.ver',
                'vacaciones.ver',
            ],
        ],
        'autorizador_tiempo_extra' => [
            'nombre' => 'Autorizador de tiempo extra',
            'descripcion' => 'Revisión y autorización de tiempo extra',
            'permisos' => [
                'empresas.ver', 'empleados.ver', 'asistencia.ver', 'tiempo_extra.ver', 'tiempo_extra.autorizar',
            ],
        ],
        'empleado' => [
            'nombre' => 'Empleado',
            'descripcion' => 'Registro y consulta de su propia asistencia',
            'permisos' => [
                'asistencia.checar', 'asistencia.propia', 'permisos_laborales.solicitar', 'tiempo_extra.solicitar',
            ],
        ],
    ];

    /**
     * Permisos de sólo consulta (terminan en ".ver"): los que tiene el modo soporte.
     *
     * @return list<string>
     */
    public static function deConsulta(): array
    {
        return array_values(array_filter(self::claves(), fn (string $clave) => str_ends_with($clave, '.ver')));
    }

    /**
     * @return list<string>
     */
    public static function claves(): array
    {
        return array_keys(array_merge(...array_values(self::PERMISOS)));
    }
}
