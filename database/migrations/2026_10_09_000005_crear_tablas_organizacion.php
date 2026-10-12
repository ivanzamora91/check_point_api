<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('divisiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clave', 20)->nullable();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'clave']);
        });

        Schema::create('departamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('division_id')->nullable()->constrained('divisiones');
            $table->string('clave', 20)->nullable();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'clave']);
        });

        Schema::create('puestos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clave', 20)->nullable();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'nombre']);
            $table->unique(['empresa_id', 'clave']);
        });

        Schema::create('empleados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            // Único por empresa, incluidas bajas y registros eliminados: un número nunca se reutiliza.
            $table->string('numero_empleado', 15);
            $table->string('nombre', 100);
            $table->string('apellido_paterno', 100);
            $table->string('apellido_materno', 100)->nullable();
            $table->string('curp', 18)->nullable();
            $table->string('rfc', 13)->nullable();
            $table->string('nss', 11)->nullable();
            $table->string('correo', 150)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('foto_ruta')->nullable();
            $table->string('estatus', 10)->default('alta')->index();
            $table->date('fecha_alta');
            $table->date('fecha_baja')->nullable();
            $table->string('motivo_baja')->nullable();
            $table->foreignId('usuario_id')->nullable()->unique()->constrained('usuarios');
            $table->marcasTiempo();
            $table->eliminacionLogica();

            $table->unique(['empresa_id', 'numero_empleado']);
            $table->unique(['empresa_id', 'curp']);
            $table->index(['empresa_id', 'apellido_paterno', 'nombre']);
        });

        Schema::create('movimientos_estatus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->string('tipo', 15);
            $table->date('fecha');
            $table->string('motivo')->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('usuarios');
            $table->timestamp('fecha_creacion')->nullable();
        });

        // Historial de dónde estuvo cada empleado: el cálculo de asistencia usa la asignación vigente en cada fecha.
        Schema::create('asignaciones_laborales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('division_id')->nullable()->constrained('divisiones');
            $table->foreignId('departamento_id')->nullable()->constrained('departamentos');
            $table->foreignId('puesto_id')->nullable()->constrained('puestos');
            $table->foreignId('jefe_empleado_id')->nullable()->constrained('empleados');
            $table->date('fecha_inicio');
            $table->date('fecha_fin')->nullable();
            $table->string('motivo')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $table->marcasTiempo();

            $table->index(['empleado_id', 'fecha_inicio']);
            $table->index(['departamento_id', 'fecha_fin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asignaciones_laborales');
        Schema::dropIfExists('movimientos_estatus');
        Schema::dropIfExists('empleados');
        Schema::dropIfExists('puestos');
        Schema::dropIfExists('departamentos');
        Schema::dropIfExists('divisiones');
    }
};
