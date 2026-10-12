<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de permisos por empresa (vacaciones, incapacidad, permiso con o sin goce…).
        Schema::create('tipos_permisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clave', 20);
            $table->string('nombre', 100);
            $table->boolean('es_con_goce')->default(true);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();

            $table->unique(['empresa_id', 'clave']);
        });

        Schema::create('permisos_laborales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->foreignId('tipo_permiso_id')->constrained('tipos_permisos');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->string('estatus', 20); // pendiente | autorizado | rechazado | cancelado
            $table->string('motivo', 255)->nullable();
            $table->foreignId('solicitado_por')->constrained('usuarios');
            $table->foreignId('autorizado_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_autorizacion')->nullable();
            $table->string('comentario', 255)->nullable();
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha_inicio', 'fecha_fin']);
        });

        // Cada corrida del motor (automática nocturna, por un cambio o pedida por una persona).
        Schema::create('ejecuciones_calculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->date('fecha_desde');
            $table->date('fecha_hasta');
            $table->json('alcance')->nullable(); // {empleado_ids?: [], departamento_id?: n}
            $table->string('motivo', 255)->nullable();
            $table->string('estatus', 20); // en_proceso | completada | fallida
            $table->foreignId('ejecutado_por')->nullable()->constrained('usuarios'); // null = automático
            $table->dateTime('fecha_hora_inicio');
            $table->dateTime('fecha_hora_fin')->nullable();
            $table->unsignedInteger('jornada_calculada')->default(0);
            $table->unsignedInteger('jornada_modificada')->default(0);
            $table->string('mensaje_error', 500)->nullable();
            $table->marcasTiempo();
        });

        // Resultado del día de cada empleado. Un recálculo que cambia algo no sobrescribe:
        // marca la anterior como no vigente y crea otra (historial).
        Schema::create('jornadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->date('fecha');
            $table->boolean('es_vigente')->default(true);
            $table->foreignId('ejecucion_calculo_id')->nullable()->constrained('ejecuciones_calculo');
            $table->string('tipo_dia', 20); // laboral | descanso | festivo | sin_turno
            $table->foreignId('turno_id')->nullable()->constrained('turnos');
            $table->foreignId('permiso_laboral_id')->nullable()->constrained('permisos_laborales');
            $table->dateTime('entrada_programada')->nullable();
            $table->dateTime('salida_programada')->nullable();
            $table->dateTime('entrada_real')->nullable();
            $table->dateTime('salida_real')->nullable();
            $table->unsignedInteger('minuto_programado')->default(0);
            $table->unsignedInteger('minuto_trabajado')->default(0);
            $table->unsignedInteger('minuto_pausa')->default(0);
            $table->unsignedInteger('minuto_neto')->default(0);
            $table->unsignedInteger('minuto_retardo')->default(0);
            $table->unsignedInteger('minuto_salida_anticipada')->default(0);
            $table->unsignedInteger('minuto_extra_calculado')->default(0);
            $table->unsignedInteger('minuto_extra_autorizado')->nullable(); // fase 7
            // completa | incompleta | en_curso | en_revision | ausencia | descanso | festivo | permiso | sin_turno
            $table->string('estatus', 20);
            $table->boolean('tiene_pendiente')->default(false);
            $table->string('detalle', 255)->nullable();
            // Firma del resultado: si un recálculo da lo mismo, no se crea otra versión.
            $table->char('huella', 40);
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha', 'es_vigente']);
            $table->index(['empresa_id', 'fecha', 'es_vigente']);
        });

        Schema::create('intervalos_jornadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->constrained('jornadas')->cascadeOnDelete();
            $table->string('tipo', 20); // trabajo | comida
            $table->dateTime('inicio')->nullable();
            $table->dateTime('fin')->nullable();
            $table->unsignedInteger('minuto')->default(0);
            $table->foreignId('evento_inicio_id')->nullable()->constrained('eventos_asistencia');
            $table->foreignId('evento_fin_id')->nullable()->constrained('eventos_asistencia');
        });

        Schema::create('incidencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->foreignId('jornada_id')->nullable()->constrained('jornadas');
            $table->date('fecha');
            // falta | retardo | salida_anticipada | checada_faltante | comida_excedida | comida_no_registrada
            // | trabajo_en_descanso | trabajo_en_festivo
            $table->string('tipo', 30);
            $table->string('origen', 20); // motor | manual
            $table->unsignedInteger('minuto')->nullable();
            $table->string('estatus', 20); // abierta | justificada | resuelta | descartada
            $table->string('descripcion', 255);
            $table->foreignId('resuelto_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_resolucion')->nullable();
            $table->string('comentario_resolucion', 255)->nullable();
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha']);
            $table->index(['empresa_id', 'estatus', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidencias');
        Schema::dropIfExists('intervalos_jornadas');
        Schema::dropIfExists('jornadas');
        Schema::dropIfExists('ejecuciones_calculo');
        Schema::dropIfExists('permisos_laborales');
        Schema::dropIfExists('tipos_permisos');
    }
};
