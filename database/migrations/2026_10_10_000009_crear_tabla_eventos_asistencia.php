<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cada checada. Nunca se borra: una corrección anula el evento y registra otro (evento_origen_id).
        // Las fechas se guardan en UTC; se interpretan con la zona horaria de la empresa.
        Schema::create('eventos_asistencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->string('tipo', 20); // entrada | salida | salida_comida | regreso_comida
            $table->string('metodo', 20); // boton | gps | facial | facial_gps | kiosco | manual
            $table->string('origen', 20); // movil | web | kiosco | manual

            // Hora que cuenta, la que reportó el dispositivo y la de llegada al servidor.
            $table->dateTime('fecha_hora_evento');
            $table->dateTime('fecha_hora_dispositivo')->nullable();
            $table->dateTime('fecha_hora_recepcion');
            $table->boolean('es_fuera_linea')->default(false);

            $table->decimal('latitud', 10, 7)->nullable();
            $table->decimal('longitud', 10, 7)->nullable();
            $table->unsignedInteger('precision_metro')->nullable();
            // Ubicación autorizada más cercana y si quedó dentro de su radio.
            $table->foreignId('ubicacion_laboral_id')->nullable()->constrained('ubicaciones_laborales');
            $table->unsignedInteger('distancia_metro')->nullable();
            $table->boolean('es_dentro_geocerca')->nullable();
            $table->string('identificador_dispositivo', 100)->nullable();

            // Reglas con las que se validó (versiones de política por nivel, métodos, geocerca).
            $table->json('politica_aplicada')->nullable();

            $table->string('estatus', 20); // aceptado | pendiente_revision | rechazado | anulado
            $table->string('codigo_motivo', 40)->nullable();
            $table->string('motivo', 255)->nullable();

            // UUID generado por el dispositivo: reintentos y sincronizaciones no duplican.
            $table->uuid('clave_idempotencia')->unique();
            $table->foreignId('evento_origen_id')->nullable()->constrained('eventos_asistencia');
            $table->foreignId('creado_por')->nullable()->constrained('usuarios');
            $table->foreignId('revisado_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_revision')->nullable();
            $table->string('comentario_revision', 255)->nullable();
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha_hora_evento']);
            $table->index(['empresa_id', 'estatus', 'fecha_hora_evento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eventos_asistencia');
    }
};
