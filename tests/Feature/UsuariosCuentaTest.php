<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);

    $this->cuenta = Cuenta::factory()->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create();
    $this->departamento = Departamento::factory()->for($this->empresa)->create();

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());
});

it('crea un usuario con rol y ámbito por empresa y le da sólo esos permisos', function () {
    $supervisor = Rol::whereNull('cuenta_id')->where('clave', 'supervisor')->first();

    $respuesta = $this->postJson('/api/v1/cuenta/usuarios', [
        'nombre' => 'Pedro Supervisor',
        'correo' => 'pedro@grupo.test',
        'accesos' => [[
            'empresa_id' => $this->empresa->id,
            'rol_ids' => [$supervisor->id],
            'departamento_ids' => [$this->departamento->id],
        ]],
    ])->assertCreated();

    expect($respuesta->json('contrasena_temporal'))->not->toBeEmpty()
        ->and($respuesta->json('data.accesos.0.roles.0.nombre'))->toBe('Supervisor')
        ->and($respuesta->json('data.accesos.0.departamento_ids'))->toBe([$this->departamento->id]);

    $pedro = Usuario::where('correo', 'pedro@grupo.test')->first();
    expect($pedro->tienePermiso('empleados.ver', $this->empresa))->toBeTrue()
        ->and($pedro->tienePermiso('empleados.crear', $this->empresa))->toBeFalse()
        ->and($pedro->departamentosPermitidos($this->empresa->id))->toBe([$this->departamento->id]);
});

it('rechaza empresas, roles o áreas que no son de la cuenta', function () {
    $ajena = Empresa::factory()->create();
    $rolAjeno = Rol::create(['cuenta_id' => $ajena->cuenta_id, 'clave' => 'x', 'nombre' => 'X']);
    $departamentoAjeno = Departamento::factory()->for($ajena)->create();

    $this->postJson('/api/v1/cuenta/usuarios', [
        'nombre' => 'Intruso',
        'correo' => 'intruso@grupo.test',
        'accesos' => [
            ['empresa_id' => $ajena->id, 'rol_ids' => [1]],
            ['empresa_id' => $this->empresa->id, 'rol_ids' => [$rolAjeno->id], 'departamento_ids' => [$departamentoAjeno->id]],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors([
        'accesos.0.empresa_id', 'accesos.1.rol_ids', 'accesos.1.departamento_ids',
    ], 'errores');
});

it('administra roles propios sin tocar las plantillas del sistema', function () {
    $id = $this->postJson('/api/v1/cuenta/roles', [
        'nombre' => 'Capturista',
        'permisos' => ['empleados.ver', 'empleados.crear'],
    ])->assertCreated()->json('data.id');

    $this->putJson("/api/v1/cuenta/roles/{$id}", ['permisos' => ['empleados.ver']])
        ->assertOk()->assertJsonPath('data.permisos', ['empleados.ver']);

    $plantilla = Rol::whereNull('cuenta_id')->where('clave', 'supervisor')->first();
    $this->putJson("/api/v1/cuenta/roles/{$plantilla->id}", ['nombre' => 'Hack'])->assertNotFound();

    $this->postJson('/api/v1/cuenta/roles', ['nombre' => 'Malo', 'permisos' => ['no.existe']])
        ->assertStatus(422)->assertJsonValidationErrors(['permisos.0'], 'errores');

    $usuario = Usuario::factory()->for($this->cuenta)->create();
    $usuario->roles()->attach($id, ['empresa_id' => $this->empresa->id]);
    $this->deleteJson("/api/v1/cuenta/roles/{$id}")->assertStatus(422)->assertJsonPath('codigo', 'ROL_EN_USO');
});

it('al desactivar un usuario cierra sus sesiones', function () {
    $usuario = Usuario::factory()->for($this->cuenta)->create();
    $usuario->createToken('web');

    $this->putJson("/api/v1/cuenta/usuarios/{$usuario->id}", ['activo' => false])
        ->assertOk()->assertJsonPath('data.activo', false);

    expect($usuario->tokens()->count())->toBe(0);
});
