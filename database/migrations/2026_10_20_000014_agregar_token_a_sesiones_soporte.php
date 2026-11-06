<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La sesión de soporte vale sólo en el inicio de sesión (token) donde se abrió: el mismo administrador
        // en otro navegador no entra en modo soporte ni cierra el de aquí.
        Schema::table('sesiones_soporte', function (Blueprint $table) {
            $table->unsignedBigInteger('token_id')->nullable()->after('usuario_id');
            $table->index(['usuario_id', 'token_id']);
        });
    }

    public function down(): void
    {
        Schema::table('sesiones_soporte', function (Blueprint $table) {
            $table->dropIndex(['usuario_id', 'token_id']);
            $table->dropColumn('token_id');
        });
    }
};
