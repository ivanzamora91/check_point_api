<?php

use App\Exports\PlantillaEmpleados;
use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);

    $cuenta = Cuenta::factory()->create();
    $this->plan = Plan::factory()->create(['limite_empleado' => 10]);
    Suscripcion::factory()->for($cuenta)->for($this->plan)->create();
    $this->empresa = Empresa::factory()->for($cuenta)->create();
    Departamento::factory()->for($this->empresa)->create(['nombre' => 'Producción', 'clave' => 'PROD']);
    Empleado::factory()->for($this->empresa)->create(['numero_empleado' => '0099']);

    Sanctum::actingAs(Usuario::factory()->for($cuenta)->administradorCuenta()->create());
});

function archivoCsv(array $filas): UploadedFile
{
    $lineas = ['numero_empleado,nombre,apellido_paterno,fecha_alta,departamento,puesto,curp'];
    foreach ($filas as $fila) {
        $lineas[] = implode(',', $fila);
    }

    return UploadedFile::fake()->createWithContent('empleados.csv', implode("\n", $lineas));
}

function importar(UploadedFile $archivo, array $opciones = []): TestResponse
{
    return test()->post('/api/v1/empresas/'.test()->empresa->id.'/empleados/importacion', ['archivo' => $archivo, ...$opciones], ['Accept' => 'application/json']);
}

it('reporta todos los errores por fila sin importar nada', function () {
    $respuesta = importar(archivoCsv([
        ['0001', 'Ana', 'Ruiz', '15/01/2026', 'Producción', '', ''],
        ['0001', 'Luis', 'Mora', '15/01/2026', 'prod', '', ''],
        ['0099', 'Eva', 'Sol', '15/01/2026', 'Producción', '', ''],
        ['0002', 'Raúl', '', '31/02/2026', 'Ventas', '', 'XXXX'],
    ]));

    $respuesta->assertStatus(422);
    $errores = collect($respuesta->json('errores'))->map(fn ($e) => "{$e['fila']}:{$e['campo']}")->all();

    expect($errores)->toContain('3:numero_empleado', '4:numero_empleado', '5:apellido_paterno', '5:fecha_alta', '5:departamento', '5:curp')
        ->and($respuesta->json('validas'))->toBe(1)
        ->and(Empleado::count())->toBe(1);
});

it('valida sin guardar y luego importa creando los catálogos faltantes', function () {
    $archivo = fn () => archivoCsv([
        ['0001', 'Ana', 'Ruiz', '15/01/2026', 'produccion', 'Operador', 'RUAA900101MDFZNN04'],
        ['0002', 'Luis', 'Mora', '2026-01-16', 'Ventas', 'Vendedor', ''],
    ]);

    importar($archivo(), ['solo_validar' => 1, 'crear_catalogos' => 1])
        ->assertOk()
        ->assertJsonPath('validas', 2)
        ->assertJsonPath('catalogos_nuevos.departamentos', ['Ventas'])
        ->assertJsonPath('catalogos_nuevos.puestos', ['Operador', 'Vendedor']);
    expect(Empleado::count())->toBe(1);

    importar($archivo(), ['crear_catalogos' => 1])->assertOk()->assertJsonPath('importados', 2);

    $ana = Empleado::where('numero_empleado', '0001')->first();
    expect($ana->asignacionVigente->departamento->nombre)->toBe('Producción')
        ->and($ana->fecha_alta->toDateString())->toBe('2026-01-15')
        ->and($ana->movimientos()->count())->toBe(1)
        ->and($this->empresa->departamentos()->where('nombre', 'Ventas')->exists())->toBeTrue();
});

it('rechaza la importación si rebasa el límite del plan', function () {
    $this->plan->update(['limite_empleado' => 2]);

    importar(archivoCsv([
        ['0001', 'Ana', 'Ruiz', '15/01/2026', '', '', ''],
        ['0002', 'Luis', 'Mora', '15/01/2026', '', '', ''],
    ]))
        ->assertStatus(422)
        ->assertJsonPath('errores.0.campo', 'general')
        ->assertJsonPath('errores.0.mensaje', 'Su plan permite 2 empleados en alta y quedan 1 lugares. Dé de baja empleados o amplíe su plan.');
});

it('importa la propia plantilla xlsx conservando ceros a la izquierda', function () {
    $contenido = Excel::raw(new PlantillaEmpleados, Maatwebsite\Excel\Excel::XLSX);
    $archivo = UploadedFile::fake()->createWithContent('plantilla.xlsx', $contenido);

    importar($archivo, ['crear_catalogos' => 1])->assertOk()->assertJsonPath('importados', 1);

    $maria = Empleado::where('nombre', 'María')->first();
    expect($maria->numero_empleado)->toBe('0001')
        ->and($maria->curp)->toBe('LOHM900101MDFPRR09')
        ->and($maria->nss)->toBe('12345678901')
        ->and($maria->asignacionVigente->puesto->nombre)->toBe('Operador');
});

it('descarga la plantilla de importación', function () {
    $this->get('/api/v1/empresas/'.$this->empresa->id.'/empleados/plantilla-importacion')
        ->assertOk()
        ->assertDownload('plantilla_empleados_'.$this->empresa->clave.'.xlsx');
});
