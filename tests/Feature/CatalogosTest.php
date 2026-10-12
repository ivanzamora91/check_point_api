<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Division;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Puesto;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());
});

function altaCon(array $asignacion): int
{
    return test()->postJson(test()->base.'/empleados', [
        'numero_empleado' => (string) random_int(1, 99999),
        'nombre' => 'Ana',
        'apellido_paterno' => 'Ruiz',
        'fecha_alta' => '2026-01-15',
        ...$asignacion,
    ])->assertCreated()->json('data.id');
}

it('elimina un catálogo que nadie usa y permite reutilizar el nombre', function () {
    $puesto = Puesto::factory()->for($this->empresa)->create(['nombre' => 'Chofer']);

    $this->deleteJson("{$this->base}/puestos/{$puesto->id}")->assertNoContent();
    expect(Puesto::withTrashed()->find($puesto->id))->toBeNull();

    $this->postJson("{$this->base}/puestos", ['nombre' => 'Chofer'])->assertCreated();
});

it('no elimina un departamento asignado a empleados y cuenta cuántos lo usan', function () {
    $departamento = Departamento::factory()->for($this->empresa)->create();
    altaCon(['departamento_id' => $departamento->id]);
    altaCon(['departamento_id' => $departamento->id]);

    $this->getJson("{$this->base}/departamentos")->assertJsonPath('data.0.empleados', 2);

    $this->deleteJson("{$this->base}/departamentos/{$departamento->id}")
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'CATALOGO_EN_USO')
        ->assertJsonPath('mensaje', 'No se puede eliminar el departamento: lo tienen asignado 2 empleado(s). Cámbielos primero o desactívelo.');
});

it('no elimina un puesto que sólo aparece en el historial', function () {
    $anterior = Puesto::factory()->for($this->empresa)->create();
    $nuevo = Puesto::factory()->for($this->empresa)->create();
    $empleado = altaCon(['puesto_id' => $anterior->id]);

    $this->postJson("{$this->base}/empleados/{$empleado}/asignaciones", ['puesto_id' => $nuevo->id, 'fecha_inicio' => '2026-03-01'])
        ->assertCreated();

    $this->getJson("{$this->base}/puestos")->assertJsonFragment(['id' => $anterior->id, 'empleados' => 0]);

    $this->deleteJson("{$this->base}/puestos/{$anterior->id}")
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'CATALOGO_EN_USO');
});

it('no elimina una división con departamentos ni un área que limita a un usuario', function () {
    $division = Division::factory()->for($this->empresa)->create();
    Departamento::factory()->for($this->empresa)->create(['division_id' => $division->id]);

    $this->deleteJson("{$this->base}/divisiones/{$division->id}")
        ->assertStatus(422)
        ->assertJsonPath('mensaje', 'No se puede eliminar la división: tiene 1 departamento(s). Muévalos a otra división primero.');

    $departamento = Departamento::factory()->for($this->empresa)->create();
    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    $supervisor->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => UsuarioAmbito::DEPARTAMENTO, 'referencia_id' => $departamento->id]);

    $this->deleteJson("{$this->base}/departamentos/{$departamento->id}")
        ->assertStatus(422)
        ->assertJsonPath('mensaje', 'No se puede eliminar el departamento: limita lo que ven 1 usuario(s). Quítelo de sus accesos primero.');
});

it('sólo quien gestiona la organización puede eliminar y nunca catálogos de otra empresa', function () {
    $puesto = Puesto::factory()->for($this->empresa)->create();
    $ajeno = Puesto::factory()->for(Empresa::factory()->for($this->cuenta))->create();

    $this->deleteJson("{$this->base}/puestos/{$ajeno->id}")->assertNotFound();

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);

    $this->deleteJson("{$this->base}/puestos/{$puesto->id}")->assertForbidden();
});
