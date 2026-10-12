<?php

use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);

    $this->cuenta = Cuenta::factory()->create();
    $this->norte = Empresa::factory()->for($this->cuenta)->create();
    $this->sur = Empresa::factory()->for($this->cuenta)->create();
    $this->ajena = Empresa::factory()->create();
});

it('limita los permisos de un rol a la empresa donde se asignó', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->norte);
    $rh->empresas()->attach($this->sur->id);

    expect($rh->tienePermiso('empleados.crear', $this->norte))->toBeTrue()
        ->and($rh->tienePermiso('empleados.crear', $this->sur))->toBeFalse()
        ->and($rh->tienePermiso('tiempo_extra.autorizar', $this->norte))->toBeFalse();
});

it('da acceso total al administrador de cuenta sólo dentro de su cuenta', function () {
    $admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();

    expect($admin->tienePermiso('empleados.crear', $this->norte))->toBeTrue()
        ->and($admin->tienePermiso('empleados.crear', $this->sur))->toBeTrue()
        ->and($admin->tienePermiso('empleados.crear', $this->ajena))->toBeFalse();
});

it('da acceso a todo al administrador del sistema', function () {
    $sistema = Usuario::factory()->sistema()->create();

    expect($sistema->tienePermiso('empleados.crear', $this->ajena))->toBeTrue();
});

it('lista sólo las empresas del ámbito del usuario', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->norte);
    Sanctum::actingAs($rh);

    $this->getJson('/api/v1/empresas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->norte->id);
});

it('responde 404 al consultar una empresa fuera del ámbito', function () {
    $admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    Sanctum::actingAs($admin);

    $this->getJson("/api/v1/empresas/{$this->norte->id}")->assertOk();
    $this->getJson("/api/v1/empresas/{$this->ajena->id}")
        ->assertNotFound()
        ->assertJsonPath('codigo', 'NO_ENCONTRADO');
});

it('responde 403 cuando el rol no incluye el permiso requerido', function () {
    $empleado = Usuario::factory()->for($this->cuenta)->empleado('X0001')->create();
    asignarRol($empleado, 'empleado', $this->norte);
    Sanctum::actingAs($empleado);

    $this->getJson("/api/v1/empresas/{$this->norte->id}")
        ->assertForbidden()
        ->assertJsonPath('codigo', 'SIN_PERMISO');
});
