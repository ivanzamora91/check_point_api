<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->nullable()->constrained('cuentas');
            $table->string('nombre', 150);
            $table->string('correo', 150)->nullable()->unique();
            $table->string('codigo_acceso', 30)->nullable()->unique();
            $table->string('contrasena');
            $table->string('tipo', 20)->index();
            $table->boolean('debe_cambiar_contrasena')->default(false);
            $table->boolean('activo')->default(true);
            $table->unsignedTinyInteger('intento_fallido')->default(0);
            $table->timestamp('bloqueado_hasta')->nullable();
            $table->timestamp('ultimo_acceso')->nullable();
            $table->string('token_recordar', 100)->nullable();
            $table->marcasTiempo();
            $table->eliminacionLogica();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->nullable()->constrained('cuentas');
            $table->string('clave', 50);
            $table->string('nombre', 100);
            $table->string('descripcion')->nullable();
            $table->boolean('es_sistema')->default(false);
            $table->marcasTiempo();

            $table->unique(['cuenta_id', 'clave']);
        });

        Schema::create('permisos', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 100)->unique();
            $table->string('modulo', 50)->index();
            $table->string('descripcion');
            $table->marcasTiempo();
        });

        Schema::create('roles_permisos', function (Blueprint $table) {
            $table->foreignId('rol_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('permiso_id')->constrained('permisos')->cascadeOnDelete();

            $table->primary(['rol_id', 'permiso_id']);
        });

        Schema::create('usuarios_empresas', function (Blueprint $table) {
            $table->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();

            $table->primary(['usuario_id', 'empresa_id']);
        });

        // empresa_id nulo = el rol aplica en todas las empresas a las que el usuario tiene acceso.
        Schema::create('usuarios_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('rol_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->cascadeOnDelete();

            $table->unique(['usuario_id', 'rol_id', 'empresa_id']);
        });

        // Restringe a un usuario a divisiones o departamentos dentro de una empresa.
        Schema::create('usuarios_ambitos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->unsignedBigInteger('referencia_id');

            $table->unique(['usuario_id', 'empresa_id', 'tipo', 'referencia_id'], 'usuarios_ambitos_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usuarios_ambitos');
        Schema::dropIfExists('usuarios_roles');
        Schema::dropIfExists('usuarios_empresas');
        Schema::dropIfExists('roles_permisos');
        Schema::dropIfExists('permisos');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('usuarios');
    }
};
