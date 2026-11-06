<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Modo soporte: un administrador del sistema consulta (sólo lectura) las empresas de una cuenta por un
        // tiempo limitado y con motivo. Es auditoría de la plataforma: no aparece en la bitácora del cliente.
        Schema::create('sesiones_soporte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->foreignId('cuenta_id')->constrained('cuentas');
            $table->string('motivo', 255);
            $table->dateTime('fecha_inicio');
            $table->dateTime('fecha_vencimiento');
            $table->dateTime('fecha_cierre')->nullable();
            $table->string('ip', 45)->nullable();
            $table->marcasTiempo();

            $table->index(['usuario_id', 'fecha_vencimiento']);
            $table->index(['cuenta_id', 'fecha_inicio']);
        });

        // Cada consulta hecha durante una sesión de soporte.
        Schema::create('accesos_soporte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sesion_soporte_id')->constrained('sesiones_soporte')->cascadeOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas');
            $table->string('metodo', 10);
            $table->string('ruta', 255);
            $table->unsignedSmallInteger('codigo_respuesta');
            $table->timestamp('fecha_creacion')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accesos_soporte');
        Schema::dropIfExists('sesiones_soporte');
    }
};
