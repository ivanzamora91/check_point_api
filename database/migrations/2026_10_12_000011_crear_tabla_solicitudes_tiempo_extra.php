<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // El motor calcula el extra; alguien lo solicita y otra persona lo autoriza (total, parcial o rechazo).
        Schema::create('solicitudes_tiempo_extra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->date('fecha');
            // Versión de la jornada al solicitar (los recálculos crean otras versiones del mismo día).
            $table->foreignId('jornada_id')->constrained('jornadas');
            $table->unsignedInteger('minuto_calculado');
            $table->unsignedInteger('minuto_solicitado');
            $table->unsignedInteger('minuto_aprobado')->nullable();
            $table->string('motivo', 255);
            $table->string('estatus', 20); // pendiente | aprobada | parcial | rechazada | cancelada
            $table->foreignId('solicitado_por')->constrained('usuarios');
            $table->foreignId('revisado_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_revision')->nullable();
            $table->string('comentario', 255)->nullable();
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha']);
            $table->index(['empresa_id', 'estatus', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_tiempo_extra');
    }
};
