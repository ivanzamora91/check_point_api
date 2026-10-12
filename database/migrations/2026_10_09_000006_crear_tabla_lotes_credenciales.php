<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Generaciones masivas de credenciales. Las contraseñas en claro sólo viven cifradas en
        // archivo_ruta hasta fecha_expiracion; después se borran (credenciales:purgar).
        Schema::create('lotes_credenciales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('generado_por')->constrained('usuarios');
            $table->json('filtro');
            $table->boolean('requiere_cambio_contrasena')->default(true);
            $table->string('estatus', 15)->default('pendiente')->index();
            $table->unsignedInteger('total')->default(0);
            $table->string('archivo_ruta')->nullable();
            $table->timestamp('fecha_expiracion')->nullable();
            $table->string('mensaje_error')->nullable();
            $table->marcasTiempo();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lotes_credenciales');
    }
};
