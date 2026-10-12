<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Regla del proyecto: tablas en plural y campos en singular, en español.
 * Las tablas internas del framework son la única excepción.
 */

const TABLAS_FRAMEWORK = [
    'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens',
];

const COLUMNAS_PROHIBIDAS = [
    'created_at', 'updated_at', 'deleted_at', 'name', 'email', 'password', 'remember_token',
    'status', 'description', 'user_id', 'company_id', 'active',
];

function tablasDominio(): array
{
    return collect(Schema::getTableListing(schema: DB::connection()->getDatabaseName(), schemaQualified: false))
        ->reject(fn (string $tabla) => in_array($tabla, TABLAS_FRAMEWORK, true))
        ->values()
        ->all();
}

it('nombra las tablas del dominio en plural', function () {
    foreach (tablasDominio() as $tabla) {
        $primeraPalabra = explode('_', $tabla)[0];

        expect($primeraPalabra)->toEndWith('s', "La tabla [{$tabla}] debe estar en plural.");
    }
});

it('no usa nombres de columna en inglés', function () {
    foreach (tablasDominio() as $tabla) {
        $prohibidas = array_intersect(Schema::getColumnListing($tabla), COLUMNAS_PROHIBIDAS);

        expect($prohibidas)->toBeEmpty("La tabla [{$tabla}] tiene columnas en inglés: ".implode(', ', $prohibidas));
    }
});
