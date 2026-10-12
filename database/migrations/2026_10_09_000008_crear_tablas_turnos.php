<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clave', 20)->nullable();
            $table->string('nombre', 100);
            $table->unsignedSmallInteger('tolerancia_entrada_minuto')->default(10);
            $table->unsignedSmallInteger('tolerancia_salida_minuto')->default(0);
            // Tiempo después de la salida a partir del cual se considera candidato a tiempo extra.
            $table->unsignedSmallInteger('minimo_extra_minuto')->default(30);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
        });

        // Horario por día de la semana (1 = lunes … 7 = domingo). Si la salida es menor o igual
        // que la entrada, la jornada termina al día siguiente (turno nocturno).
        Schema::create('dias_turnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('turno_id')->constrained('turnos')->cascadeOnDelete();
            $table->unsignedTinyInteger('dia_semana');
            $table->boolean('es_laboral')->default(true);
            $table->time('hora_entrada')->nullable();
            $table->time('hora_salida')->nullable();

            $table->unique(['turno_id', 'dia_semana']);
        });

        Schema::create('pausas_turnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('turno_id')->constrained('turnos')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->time('hora_inicio')->nullable();
            $table->unsignedSmallInteger('duracion_minuto');
            $table->boolean('es_pagada')->default(true);
            $table->boolean('requiere_checada')->default(false);
        });

        Schema::create('rotaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            // dia: cada paso dura un día (12x36, 4x4). semana: cada paso dura una semana (de lunes a domingo).
            $table->string('unidad', 10)->default('semana');
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
        });

        Schema::create('pasos_rotaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rotacion_id')->constrained('rotaciones')->cascadeOnDelete();
            $table->unsignedSmallInteger('posicion');
            // Nulo = descanso.
            $table->foreignId('turno_id')->nullable()->constrained('turnos');

            $table->unique(['rotacion_id', 'posicion']);
        });

        Schema::create('asignaciones_turnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->foreignId('turno_id')->nullable()->constrained('turnos');
            $table->foreignId('rotacion_id')->nullable()->constrained('rotaciones');
            // Paso de la rotación que corresponde a fecha_inicio.
            $table->unsignedSmallInteger('posicion_inicial')->default(0);
            $table->date('fecha_inicio');
            $table->date('fecha_fin')->nullable();
            $table->string('motivo')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha_inicio']);
        });

        Schema::create('dias_festivos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->date('fecha');
            $table->string('nombre', 100);
            // Descanso obligatorio (LFT art. 74): no se cuenta como falta si no se trabaja.
            $table->boolean('es_obligatorio')->default(true);
            $table->marcasTiempo();

            $table->unique(['empresa_id', 'fecha']);
        });

        // Cambios puntuales a lo programado: toda la empresa (empleado_id nulo) o un empleado.
        Schema::create('excepciones_calendario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->nullable()->constrained('empleados');
            $table->date('fecha');
            // descanso | laboral | cambio_turno
            $table->string('tipo', 15);
            $table->foreignId('turno_id')->nullable()->constrained('turnos');
            $table->string('motivo')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $table->marcasTiempo();

            $table->index(['empresa_id', 'fecha']);
            $table->index(['empleado_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excepciones_calendario');
        Schema::dropIfExists('dias_festivos');
        Schema::dropIfExists('asignaciones_turnos');
        Schema::dropIfExists('pasos_rotaciones');
        Schema::dropIfExists('rotaciones');
        Schema::dropIfExists('pausas_turnos');
        Schema::dropIfExists('dias_turnos');
        Schema::dropIfExists('turnos');
    }
};
