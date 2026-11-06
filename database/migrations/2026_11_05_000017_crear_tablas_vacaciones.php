<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vacaciones administradas por Kron (plan, sección 14): política por empresa, saldo por aniversario,
 * consumo por solicitud, ajustes de RH y aprobación por pasos (jefe directo → Recursos Humanos).
 * Las solicitudes son permisos laborales de tipo VAC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_vacaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas');
            $table->boolean('activo')->default(false);
            // Días por años de antigüedad: [{desde: 1, hasta: 1, dias: 12}, …]; pasado el último rango, el último.
            $table->json('tabla_dia');
            $table->unsignedSmallInteger('mes_caducidad')->nullable();
            $table->unsignedSmallInteger('dia_anticipacion')->default(0);
            $table->unsignedSmallInteger('dia_maximo_solicitud')->nullable();
            // Pasos de aprobación en orden: ["jefe_directo", "recursos_humanos"].
            $table->json('paso');
            $table->string('envio_microsip', 20)->default('prenomina'); // ninguno | prenomina | documento
            $table->date('fecha_corte')->nullable();
            $table->marcasTiempo();
        });

        Schema::create('periodos_vacaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->unsignedSmallInteger('aniversario'); // 1 = al cumplir el primer año
            $table->date('fecha_inicial');
            $table->decimal('dia_otorgado', 6, 2);
            // Lo que ya había tomado antes de la carga inicial (fecha de corte).
            $table->decimal('dia_tomado_previo', 6, 2)->default(0);
            $table->date('fecha_caducidad')->nullable();
            $table->string('origen', 20); // kron | carga
            $table->string('clave_externa', 20)->nullable(); // PERIODO_VAC_ID si vino de Microsip
            $table->marcasTiempo();

            $table->unique(['empleado_id', 'aniversario']);
            $table->index(['empresa_id', 'fecha_inicial']);
        });

        Schema::create('usos_periodos_vacaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permiso_laboral_id')->constrained('permisos_laborales');
            $table->foreignId('periodo_vacaciones_id')->constrained('periodos_vacaciones');
            $table->decimal('dia', 6, 2);
            $table->marcasTiempo();
        });

        Schema::create('ajustes_vacaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->foreignId('periodo_vacaciones_id')->constrained('periodos_vacaciones');
            $table->decimal('dia', 6, 2); // positivo suma, negativo resta
            $table->string('motivo', 255);
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->marcasTiempo();
        });

        // Un renglón por paso de cada solicitud de vacaciones.
        Schema::create('aprobaciones_permisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permiso_laboral_id')->constrained('permisos_laborales');
            $table->unsignedTinyInteger('paso');
            $table->string('tipo', 20); // jefe_directo | recursos_humanos
            // Quién debe aprobar (el usuario del jefe directo); null = cualquiera de RH con el empleado en su ámbito.
            $table->foreignId('aprobador_id')->nullable()->constrained('usuarios');
            $table->string('estatus', 20)->default('pendiente'); // pendiente | aprobado | rechazado | omitido
            $table->foreignId('resuelto_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_resolucion')->nullable();
            $table->string('comentario', 255)->nullable();
            $table->marcasTiempo();

            $table->unique(['permiso_laboral_id', 'paso']);
            $table->index(['aprobador_id', 'estatus']);
        });

        Schema::table('permisos_laborales', function (Blueprint $table) {
            $table->decimal('dia', 6, 2)->nullable()->after('fecha_fin'); // días hábiles (vacaciones)
            $table->unsignedTinyInteger('paso_actual')->nullable()->after('estatus');
        });
    }

    public function down(): void
    {
        Schema::table('permisos_laborales', function (Blueprint $table) {
            $table->dropColumn(['dia', 'paso_actual']);
        });
        Schema::dropIfExists('aprobaciones_permisos');
        Schema::dropIfExists('ajustes_vacaciones');
        Schema::dropIfExists('usos_periodos_vacaciones');
        Schema::dropIfExists('periodos_vacaciones');
        Schema::dropIfExists('politicas_vacaciones');
    }
};
