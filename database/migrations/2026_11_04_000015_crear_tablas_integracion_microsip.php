<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Integración con Microsip Nómina (plan, sección 13): agentes locales y órdenes que ejecutan. */
return new class extends Migration
{
    public function up(): void
    {
        // Agente instalado en la PC de RH; se vincula con un código de un solo uso, igual que un kiosco.
        Schema::create('agentes_microsip', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            $table->string('nombre_equipo', 100)->nullable();
            $table->string('version', 20)->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->char('codigo_vinculacion_hash', 64)->nullable();
            $table->dateTime('fecha_expiracion_codigo')->nullable();
            $table->dateTime('fecha_vinculacion')->nullable();
            $table->dateTime('fecha_ultimo_uso')->nullable();
            $table->boolean('activo')->default(true);
            $table->foreignId('registrado_por')->constrained('usuarios');
            $table->marcasTiempo();

            $table->unique(['empresa_id', 'nombre']);
        });

        // Orden para el agente (exportar a una nómina o revertir). El portal recibe un código de un solo uso
        // que pasa al agente; el agente descarga el contenido directo de Kron y reporta el resultado.
        Schema::create('ordenes_microsip', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('agente_microsip_id')->nullable()->constrained('agentes_microsip');
            $table->string('tipo', 20); // exportar | revertir
            $table->unsignedBigInteger('nomina_microsip'); // NOMINA_ID en Microsip
            $table->json('contenido')->nullable();
            $table->char('codigo_hash', 64)->nullable()->unique();
            $table->dateTime('fecha_expiracion');
            $table->string('estatus', 20)->default('pendiente'); // pendiente | tomada | completada | fallida
            $table->json('resultado')->nullable();
            $table->string('mensaje', 500)->nullable();
            $table->dateTime('fecha_toma')->nullable();
            $table->dateTime('fecha_conclusion')->nullable();
            $table->foreignId('solicitado_por')->constrained('usuarios');
            $table->marcasTiempo();

            $table->index(['empresa_id', 'fecha_creacion']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ordenes_microsip');
        Schema::dropIfExists('agentes_microsip');
    }
};
