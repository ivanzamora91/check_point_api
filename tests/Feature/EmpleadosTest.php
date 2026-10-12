<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Division;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Puesto;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use Database\Seeders\PermisosSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);

    $this->cuenta = Cuenta::factory()->create();
    $plan = Plan::factory()->create(['limite_empleado' => 3]);
    Suscripcion::factory()->for($this->cuenta)->for($plan)->create();

    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['clave' => 'NOR']);
    $this->otraEmpresa = Empresa::factory()->for($this->cuenta)->create(['clave' => 'SUR']);

    $this->division = Division::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    $this->produccion = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Producción', 'division_id' => $this->division->id]);
    $this->almacen = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Almacén']);
    $this->puesto = Puesto::factory()->for($this->empresa)->create(['nombre' => 'Operador']);

    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    Sanctum::actingAs($this->admin);
});

function altaEmpleado(array $datos = []): TestResponse
{
    return test()->postJson('/api/v1/empresas/'.test()->empresa->id.'/empleados', [
        'numero_empleado' => '0001',
        'nombre' => 'María',
        'apellido_paterno' => 'López',
        'fecha_alta' => '2026-01-15',
        'departamento_id' => test()->produccion->id,
        'puesto_id' => test()->puesto->id,
        ...$datos,
    ]);
}

it('da de alta un empleado con su asignación y toma la división del departamento', function () {
    altaEmpleado(['numero_empleado' => 'a12'])
        ->assertCreated()
        ->assertJsonPath('data.numero_empleado', 'A12')
        ->assertJsonPath('data.estatus', 'alta')
        ->assertJsonPath('data.asignacion.departamento.nombre', 'Producción');

    $empleado = Empleado::first();
    expect($empleado->asignacionVigente->division_id)->toBe($this->division->id)
        ->and($empleado->movimientos()->pluck('tipo')->all())->toBe(['alta']);
});

it('no repite el número de empleado dentro de la empresa pero sí permite el mismo en otra', function () {
    altaEmpleado()->assertCreated();

    altaEmpleado(['nombre' => 'Otra'])
        ->assertStatus(422)
        ->assertJsonPath('errores.numero_empleado.0', 'Ya existe un empleado con ese número en la empresa (incluidas bajas).');

    $this->postJson("/api/v1/empresas/{$this->otraEmpresa->id}/empleados", [
        'numero_empleado' => '0001', 'nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'fecha_alta' => '2026-01-15',
    ])->assertCreated();
});

it('respeta el límite de empleados en alta del plan en todo el grupo', function () {
    altaEmpleado(['numero_empleado' => '1'])->assertCreated();
    altaEmpleado(['numero_empleado' => '2'])->assertCreated();
    $this->postJson("/api/v1/empresas/{$this->otraEmpresa->id}/empleados", [
        'numero_empleado' => '3', 'nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'fecha_alta' => '2026-01-15',
    ])->assertCreated();

    altaEmpleado(['numero_empleado' => '4'])
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'LIMITE_EMPLEADOS');
});

it('da de baja cerrando la asignación y desactivando su usuario, y permite el reingreso', function () {
    $id = altaEmpleado()->json('data.id');
    $usuario = Usuario::factory()->for($this->cuenta)->empleado('NOR0001')->create();
    Empleado::find($id)->update(['usuario_id' => $usuario->id]);
    $usuario->createToken('movil');

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/baja", ['fecha' => '2026-03-31', 'motivo' => 'Renuncia'])
        ->assertOk()
        ->assertJsonPath('data.estatus', 'baja');

    expect(Empleado::find($id)->asignacionVigente)->toBeNull()
        ->and($usuario->fresh()->activo)->toBeFalse()
        ->and($usuario->tokens()->count())->toBe(0);

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/baja", ['fecha' => '2026-04-01', 'motivo' => 'Otra'])
        ->assertStatus(422)->assertJsonPath('codigo', 'EMPLEADO_YA_DE_BAJA');

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/reingreso", ['fecha' => '2026-03-31'])
        ->assertStatus(422)->assertJsonPath('codigo', 'FECHA_INVALIDA');

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/reingreso", ['fecha' => '2026-06-01'])
        ->assertOk()
        ->assertJsonPath('data.estatus', 'alta')
        ->assertJsonPath('data.numero_empleado', '0001')
        ->assertJsonPath('data.asignacion.departamento.nombre', 'Producción');

    expect($usuario->fresh()->activo)->toBeTrue()
        ->and(Empleado::find($id)->movimientos()->orderBy('id')->pluck('tipo')->all())->toBe(['alta', 'baja', 'reingreso']);
});

it('conserva el historial al cambiar de departamento', function () {
    $id = altaEmpleado()->json('data.id');

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/asignaciones", [
        'departamento_id' => $this->almacen->id,
        'fecha_inicio' => '2026-02-01',
        'motivo' => 'Cambio de área',
    ])->assertCreated()->assertJsonPath('data.departamento.nombre', 'Almacén');

    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}")
        ->assertJsonPath('data.asignacion.departamento.nombre', 'Almacén')
        ->assertJsonPath('data.asignaciones.1.fecha_fin', '2026-01-31')
        ->assertJsonPath('data.asignaciones.1.departamento.nombre', 'Producción');

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}/asignaciones", [
        'departamento_id' => $this->produccion->id,
        'fecha_inicio' => '2026-01-20',
    ])->assertStatus(422)->assertJsonPath('codigo', 'FECHA_INVALIDA');
});

it('no permite cambiar el número de empleado ni la fecha de alta al editar', function () {
    $id = altaEmpleado()->json('data.id');

    $this->putJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}", ['numero_empleado' => '9', 'fecha_alta' => '2020-01-01'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['numero_empleado', 'fecha_alta'], 'errores');

    $this->putJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$id}", ['telefono' => '5511112222', 'curp' => 'lohm900101mdfprr09'])
        ->assertOk()
        ->assertJsonPath('data.curp', 'LOHM900101MDFPRR09');
});

it('aplica permisos por rol: RH crea, el supervisor sólo consulta', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);

    Sanctum::actingAs($rh);
    altaEmpleado()->assertCreated();
    $this->getJson("/api/v1/empresas/{$this->otraEmpresa->id}/empleados")->assertNotFound();

    Sanctum::actingAs($supervisor);
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertOk()->assertJsonCount(1, 'data');
    altaEmpleado(['numero_empleado' => '2'])->assertForbidden();
});

it('limita al supervisor a los empleados de su ámbito', function () {
    $enProduccion = altaEmpleado(['numero_empleado' => '1'])->json('data.id');
    $enAlmacen = altaEmpleado(['numero_empleado' => '2', 'departamento_id' => $this->almacen->id])->json('data.id');

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    $supervisor->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => UsuarioAmbito::DIVISION, 'referencia_id' => $this->division->id]);

    Sanctum::actingAs($supervisor);
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $enProduccion);
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados/{$enAlmacen}")->assertNotFound();
});

it('valida catálogos dentro de la empresa y no deja tocar los de otra', function () {
    $this->postJson("/api/v1/empresas/{$this->empresa->id}/departamentos", ['nombre' => 'Producción'])
        ->assertStatus(422)->assertJsonValidationErrors(['nombre'], 'errores');

    $divisionAjena = Division::factory()->for($this->otraEmpresa)->create();
    $this->postJson("/api/v1/empresas/{$this->empresa->id}/departamentos", ['nombre' => 'Calidad', 'division_id' => $divisionAjena->id])
        ->assertStatus(422)->assertJsonValidationErrors(['division_id'], 'errores');

    $departamentoAjeno = Departamento::factory()->for($this->otraEmpresa)->create();
    $this->putJson("/api/v1/empresas/{$this->empresa->id}/departamentos/{$departamentoAjeno->id}", ['nombre' => 'X'])
        ->assertNotFound();

    $this->putJson("/api/v1/empresas/{$this->empresa->id}/divisiones/{$this->division->id}", ['activo' => false])
        ->assertOk()->assertJsonPath('data.activo', false);

    $this->postJson("/api/v1/empresas/{$this->empresa->id}/puestos", ['nombre' => 'Supervisor'])
        ->assertCreated()->assertJsonPath('data.activo', true);
});
