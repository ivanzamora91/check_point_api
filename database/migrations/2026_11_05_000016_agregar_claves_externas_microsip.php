<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importación desde Microsip (plan, sección 13.2): cada empleado, departamento y puesto guarda su clave de Microsip
 * (EMPLEADO_ID, DEPTO_NO_ID, PUESTO_NO_ID) para actualizar en vez de duplicar y para exportar la prenómina.
 */
return new class extends Migration
{
    private const TABLAS = ['empleados', 'departamentos', 'puestos'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->string('clave_externa', 20)->nullable()->after('empresa_id');
                $table->unique(['empresa_id', 'clave_externa']);
            });
        }

        // La orden de importar no es de una nómina; al aplicarla queda quién y cuándo.
        Schema::table('ordenes_microsip', function (Blueprint $table) {
            $table->unsignedBigInteger('nomina_microsip')->nullable()->change();
            $table->dateTime('fecha_aplicacion')->nullable()->after('fecha_conclusion');
            $table->foreignId('aplicado_por')->nullable()->after('solicitado_por')->constrained('usuarios');
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_microsip', function (Blueprint $table) {
            $table->dropConstrainedForeignId('aplicado_por');
            $table->dropColumn('fecha_aplicacion');
        });

        foreach (self::TABLAS as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropUnique(['empresa_id', 'clave_externa']);
                $table->dropColumn('clave_externa');
            });
        }
    }
};
