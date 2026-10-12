<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas', function (Blueprint $table) {
            // Una suspensión manual no se levanta con el cálculo automático de vigencia.
            $table->boolean('es_suspension_manual')->default(false)->after('motivo_suspension');
        });

        // Cada renovación es un registro nuevo; el historial completo queda en esta tabla.
        Schema::create('suscripciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas');
            $table->foreignId('plan_id')->constrained('planes');
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->unsignedSmallInteger('dias_gracia')->default(15);
            $table->string('estatus', 20)->default('activa');
            $table->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $table->string('nota')->nullable();
            $table->marcasTiempo();

            $table->index(['cuenta_id', 'fecha_vencimiento']);
        });

        // Evita repetir recordatorios de vencimiento.
        Schema::create('avisos_suscripciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('suscripcion_id')->constrained('suscripciones')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->timestamp('fecha_envio');

            $table->unique(['suscripcion_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avisos_suscripciones');
        Schema::dropIfExists('suscripciones');

        Schema::table('cuentas', function (Blueprint $table) {
            $table->dropColumn('es_suspension_manual');
        });
    }
};
