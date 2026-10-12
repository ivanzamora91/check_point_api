<?php

use App\Models\Auditoria;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
});

it('inicia sesión con correo y devuelve token y perfil', function () {
    $usuario = Usuario::factory()->administradorCuenta()->create(['correo' => 'admin@grupo.test']);
    Empresa::factory()->for($usuario->cuenta)->create(['clave' => 'GRP1']);

    $respuesta = $this->postJson('/api/v1/autenticacion/inicio-sesion', [
        'usuario' => 'ADMIN@grupo.test',
        'contrasena' => 'Contrasena1',
    ]);

    $respuesta->assertOk()
        ->assertJsonStructure(['token', 'usuario' => ['id', 'tipo', 'cuenta', 'permisos', 'empresas']])
        ->assertJsonPath('usuario.empresas.0.clave', 'GRP1')
        ->assertJsonPath('usuario.empresas.0.permisos', ['*']);

    expect(Auditoria::where('accion', 'inicio_sesion')->where('usuario_id', $usuario->id)->exists())->toBeTrue();
});

it('inicia sesión con código de acceso sin importar mayúsculas', function () {
    Usuario::factory()->empleado('DEMN0001')->create();

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'demn0001', 'contrasena' => 'Contrasena1'])
        ->assertOk()
        ->assertJsonPath('usuario.tipo', 'empleado');
});

it('rechaza credenciales inválidas con un mensaje genérico', function () {
    Usuario::factory()->create(['correo' => 'rh@grupo.test']);

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Incorrecta1'])
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'CREDENCIALES_INVALIDAS');

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'nadie@grupo.test', 'contrasena' => 'Incorrecta1'])
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'CREDENCIALES_INVALIDAS');
});

it('bloquea al usuario tras cinco intentos fallidos', function () {
    $usuario = Usuario::factory()->create(['correo' => 'rh@grupo.test']);

    foreach (range(1, 5) as $intento) {
        $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Incorrecta1']);
    }

    expect($usuario->fresh()->estaBloqueado())->toBeTrue();

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Contrasena1'])
        ->assertStatus(423)
        ->assertJsonPath('codigo', 'USUARIO_BLOQUEADO');
});

it('valida los campos requeridos con el formato de error en español', function () {
    $this->postJson('/api/v1/autenticacion/inicio-sesion', [])
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'VALIDACION')
        ->assertJsonValidationErrors(['usuario', 'contrasena'], 'errores');
});

it('rechaza a usuarios desactivados', function () {
    Usuario::factory()->create(['correo' => 'rh@grupo.test', 'activo' => false]);

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Contrasena1'])
        ->assertStatus(403)
        ->assertJsonPath('codigo', 'USUARIO_INACTIVO');
});

it('impide el acceso de usuarios de una cuenta suspendida excepto al administrador de cuenta', function () {
    $cuenta = Cuenta::factory()->suspendida()->create();
    Usuario::factory()->for($cuenta)->create(['correo' => 'rh@grupo.test']);
    $admin = Usuario::factory()->for($cuenta)->administradorCuenta()->create(['correo' => 'admin@grupo.test']);

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Contrasena1'])
        ->assertStatus(423)
        ->assertJsonPath('codigo', 'CUENTA_SUSPENDIDA');

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'admin@grupo.test', 'contrasena' => 'Contrasena1'])
        ->assertOk()
        ->assertJsonPath('usuario.cuenta.estatus', 'suspendida');

    Sanctum::actingAs($admin);
    $this->getJson('/api/v1/empresas')->assertStatus(423);
});

it('exige cambiar la contraseña generada antes de operar', function () {
    $usuario = Usuario::factory()->empleado('DEMN0002')->create(['debe_cambiar_contrasena' => true]);
    Sanctum::actingAs($usuario);

    $this->getJson('/api/v1/empresas')
        ->assertStatus(403)
        ->assertJsonPath('codigo', 'CAMBIO_CONTRASENA_REQUERIDO');

    $this->putJson('/api/v1/autenticacion/contrasena', [
        'contrasena_actual' => 'Contrasena1',
        'contrasena_nueva' => 'luna2024',
        'confirmacion_contrasena' => 'luna2024',
    ])->assertNoContent();

    expect($usuario->fresh()->debe_cambiar_contrasena)->toBeFalse();
    $this->getJson('/api/v1/empresas')->assertOk();
});

it('cierra sesión revocando el token', function () {
    $usuario = Usuario::factory()->create(['correo' => 'rh@grupo.test']);

    $token = $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'rh@grupo.test', 'contrasena' => 'Contrasena1'])
        ->json('token');

    $this->withToken($token)->postJson('/api/v1/autenticacion/cierre-sesion')->assertNoContent();

    expect($usuario->tokens()->count())->toBe(0);
});

it('responde 401 con código cuando no hay sesión', function () {
    $this->getJson('/api/v1/autenticacion/yo')
        ->assertStatus(401)
        ->assertJsonPath('codigo', 'NO_AUTENTICADO');
});
