<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jefe por departamento: todos sus empleados lo toman como jefe directo, salvo los que tengan uno propio
 * en su asignación laboral (excepción por empleado). Lo usa la aprobación de vacaciones (plan, sección 14).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departamentos', function (Blueprint $table) {
            $table->foreignId('jefe_empleado_id')->nullable()->after('division_id')->constrained('empleados');
        });
    }

    public function down(): void
    {
        Schema::table('departamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('jefe_empleado_id');
        });
    }
};
