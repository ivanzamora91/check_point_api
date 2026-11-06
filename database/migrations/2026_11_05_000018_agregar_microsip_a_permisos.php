<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vacaciones con documento en Microsip (plan, sección 14.6): cada solicitud autorizada queda "por registrar"
 * hasta que RH la envía con el agente; se guarda el VACACIONES_ID para no duplicarla en la prenómina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permisos_laborales', function (Blueprint $table) {
            // por_registrar | registrado | error | por_cancelar | cancelado (null = no aplica)
            $table->string('estatus_microsip', 20)->nullable()->after('paso_actual')->index();
            $table->string('clave_externa', 20)->nullable()->after('estatus_microsip'); // VACACIONES_ID
            $table->string('mensaje_microsip', 255)->nullable()->after('clave_externa');
        });
    }

    public function down(): void
    {
        Schema::table('permisos_laborales', function (Blueprint $table) {
            $table->dropIndex(['estatus_microsip']);
            $table->dropColumn(['estatus_microsip', 'clave_externa', 'mensaje_microsip']);
        });
    }
};
