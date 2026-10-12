<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rostro registrado de un empleado. No se guardan fotos: sólo las plantillas (vectores), cifradas.
        Schema::create('perfiles_faciales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->constrained('empleados');
            $table->longText('plantilla')->nullable(); // cifrada; se borra al revocar
            $table->unsignedTinyInteger('muestra');
            $table->decimal('calidad', 4, 3);
            $table->string('version_modelo', 60);
            $table->string('estatus', 20); // activo | revocado
            // Consentimiento expreso (LFPDPPP: datos biométricos son sensibles).
            $table->string('version_aviso', 20);
            $table->dateTime('fecha_consentimiento');
            $table->foreignId('registrado_por')->constrained('usuarios');
            $table->foreignId('revocado_por')->nullable()->constrained('usuarios');
            $table->dateTime('fecha_revocacion')->nullable();
            $table->string('motivo_revocacion', 255)->nullable();
            $table->marcasTiempo();

            $table->index(['empresa_id', 'estatus']);
            $table->index(['empleado_id', 'estatus']);
        });

        // Puestos de checada compartidos (tableta o PC con cámara) que identifican al empleado por su rostro.
        Schema::create('kioscos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('nombre', 100);
            $table->foreignId('ubicacion_laboral_id')->nullable()->constrained('ubicaciones_laborales');
            // Credencial del dispositivo (sólo su hash) y código de un solo uso para vincularlo.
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

        // Cada intento de verificación (aunque falle), para auditoría y calibración del umbral.
        Schema::create('verificaciones_faciales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('empleado_id')->nullable()->constrained('empleados');
            $table->foreignId('perfil_facial_id')->nullable()->constrained('perfiles_faciales');
            $table->foreignId('kiosco_id')->nullable()->constrained('kioscos');
            $table->string('contexto', 20); // movil | kiosco
            // coincide | no_coincide | ambiguo | sin_rostro | prueba_vida_fallida | sin_perfil
            $table->string('resultado', 30);
            $table->decimal('puntaje_coincidencia', 5, 4)->nullable();
            $table->decimal('puntaje_segundo', 5, 4)->nullable();
            $table->decimal('giro_cabeza', 5, 3)->nullable();
            $table->unsignedTinyInteger('captura');
            $table->unsignedInteger('milisegundo');
            $table->marcasTiempo();

            $table->index(['empresa_id', 'fecha_creacion']);
            $table->index(['empleado_id', 'fecha_creacion']);
        });

        Schema::table('eventos_asistencia', function (Blueprint $table) {
            $table->foreignId('verificacion_facial_id')->nullable()->after('identificador_dispositivo')->constrained('verificaciones_faciales');
            $table->foreignId('kiosco_id')->nullable()->after('verificacion_facial_id')->constrained('kioscos');
        });
    }

    public function down(): void
    {
        Schema::table('eventos_asistencia', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kiosco_id');
            $table->dropConstrainedForeignId('verificacion_facial_id');
        });
        Schema::dropIfExists('verificaciones_faciales');
        Schema::dropIfExists('kioscos');
        Schema::dropIfExists('perfiles_faciales');
    }
};
