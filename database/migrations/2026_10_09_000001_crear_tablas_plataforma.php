<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100);
            $table->string('descripcion')->nullable();
            $table->unsignedInteger('limite_empresa');
            $table->unsignedInteger('limite_empleado');
            $table->boolean('incluye_facial')->default(false);
            $table->boolean('incluye_kiosco')->default(false);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
        });

        Schema::create('cuentas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 150);
            $table->string('razon_social', 200)->nullable();
            $table->string('rfc', 13)->nullable();
            $table->string('correo_contacto', 150)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('estatus', 20)->default('activa')->index();
            $table->timestamp('fecha_suspension')->nullable();
            $table->string('motivo_suspension')->nullable();
            $table->marcasTiempo();
            $table->eliminacionLogica();
        });

        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas');
            $table->string('clave', 6)->unique();
            $table->string('nombre', 150);
            $table->string('razon_social', 200)->nullable();
            $table->string('rfc', 13)->nullable();
            $table->string('zona_horaria', 50)->default('America/Mexico_City');
            $table->string('logo_ruta')->nullable();
            $table->json('configuracion')->nullable();
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empresas');
        Schema::dropIfExists('cuentas');
        Schema::dropIfExists('planes');
    }
};
