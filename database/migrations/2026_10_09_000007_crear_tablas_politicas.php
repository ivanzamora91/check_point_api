<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ubicaciones_laborales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            $table->string('direccion')->nullable();
            $table->decimal('latitud', 10, 7);
            $table->decimal('longitud', 10, 7);
            $table->unsignedInteger('radio_metro')->default(150);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
        });

        // Una política por nivel y referencia (la de nivel empresa tiene referencia_id nula).
        Schema::create('politicas_asistencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nivel', 15);
            $table->unsignedBigInteger('referencia_id')->nullable();
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();

            $table->unique(['empresa_id', 'nivel', 'referencia_id']);
        });

        // Cada cambio es una versión nueva con vigencia; las pasadas no se modifican.
        // Campo nulo = heredar del nivel superior (la versión de empresa siempre trae todos).
        Schema::create('versiones_politicas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('politica_asistencia_id')->constrained('politicas_asistencia')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->date('fecha_inicio_vigencia');
            $table->date('fecha_fin_vigencia')->nullable();

            $table->boolean('permite_boton')->nullable();
            $table->boolean('permite_gps')->nullable();
            $table->boolean('permite_facial')->nullable();
            $table->boolean('permite_facial_gps')->nullable();
            $table->boolean('permite_kiosco')->nullable();
            $table->boolean('requiere_prueba_vida')->nullable();
            $table->boolean('permite_fuera_linea')->nullable();
            $table->unsignedInteger('precision_maxima_metro')->nullable();
            // null = heredar. false = puede checar desde cualquier lugar (el GPS sólo se registra).
            // true = debe estar dentro de alguna de las ubicaciones de esta versión (versiones_politicas_ubicaciones).
            $table->boolean('restringe_ubicacion')->nullable();

            $table->string('modalidad_comida', 15)->nullable();
            $table->unsignedSmallInteger('duracion_comida_minuto')->nullable();
            $table->unsignedSmallInteger('tolerancia_comida_minuto')->nullable();
            $table->boolean('es_comida_pagada')->nullable();

            $table->foreignId('creado_por')->nullable()->constrained('usuarios');
            $table->string('motivo')->nullable();
            $table->marcasTiempo();

            $table->unique(['politica_asistencia_id', 'version']);
            $table->index(['politica_asistencia_id', 'fecha_inicio_vigencia'], 'versiones_politicas_vigencia');
        });

        Schema::create('versiones_politicas_ubicaciones', function (Blueprint $table) {
            $table->foreignId('version_politica_id')->constrained('versiones_politicas')->cascadeOnDelete();
            $table->foreignId('ubicacion_laboral_id')->constrained('ubicaciones_laborales');

            $table->primary(['version_politica_id', 'ubicacion_laboral_id'], 'versiones_politicas_ubicaciones_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('versiones_politicas_ubicaciones');
        Schema::dropIfExists('versiones_politicas');
        Schema::dropIfExists('politicas_asistencia');
        Schema::dropIfExists('ubicaciones_laborales');
    }
};
