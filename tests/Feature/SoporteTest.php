<?php

use App\Models\AccesoSoporte;
use App\Models\Auditoria;
use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * Modo soporte: el administrador del sistema consulta una cuenta en sólo lectura, por tiempo limitado y con
 * motivo. Se audita en la plataforma (sesiones_soporte / accesos_soporte), nunca en la bitácora del cliente.
 */
beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-04 10:00:00');

    $cuenta = fn () => tap(Cuenta::factory()->create(), fn ($c) => Suscripcion::factory()->for($c)
        ->for(Plan::factory()->create(['limite_empleado' => 50, 'limite_empresa' => 5]))->create());

    $this->cuenta = $cuenta();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create();
    $this->otraCuenta = $cuenta();
    $this->ajena = Empresa::factory()->for($this->otraCuenta)->create();

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());
    $departamento = Departamento::factory()->for($this->empresa)->create();
    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados", [
        'numero_empleado' => '1', 'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'fecha_alta' => '2026-01-01', 'departamento_id' => $departamento->id,
    ])->assertCreated();

    $this->admin = Usuario::factory()->sistema()->create(['nombre' => 'Soporte IBS']);
    Sanctum::actingAs($this->admin);
});

function abrirSoporte(int $minutos = 60): TestResponse
{
    return test()->postJson('/api/v1/sistema/cuentas/'.test()->cuenta->id.'/soporte', [
        'motivo' => 'El cliente reporta faltas que no le corresponden',
        'minutos' => $minutos,
    ]);
}

it('sin sesión de soporte no entra a ninguna empresa', function () {
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertNotFound();
});

it('con sesión consulta las empresas de esa cuenta, en sólo lectura', function () {
    abrirSoporte()->assertCreated()
        ->assertJsonPath('data.cuenta.id', $this->cuenta->id)
        ->assertJsonPath('data.vigente', true)
        ->assertJsonPath('data.empresas.0.id', $this->empresa->id);
    $this->admin->olvidarAccesos();

    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertOk()->assertJsonPath('data.0.nombre', 'Ana');

    // Ni cambios…
    $this->postJson("/api/v1/empresas/{$this->empresa->id}/empleados", [
        'numero_empleado' => '2', 'nombre' => 'X', 'apellido_paterno' => 'Y', 'fecha_alta' => '2026-03-01',
    ])->assertForbidden()->assertJsonPath('codigo', 'SOPORTE_SOLO_LECTURA');
    // …ni datos que exigen permisos de gestión (contraseñas de credenciales, rostros, kioscos).
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/lotes-credenciales")->assertForbidden();
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/kioscos")->assertForbidden();
    // …ni otras cuentas.
    $this->getJson("/api/v1/empresas/{$this->ajena->id}/empleados")->assertNotFound();
});

it('audita cada consulta en la plataforma y no escribe en la bitácora del cliente', function () {
    abrirSoporte()->assertCreated();
    $this->admin->olvidarAccesos();
    $bitacoraAntes = Auditoria::where('cuenta_id', $this->cuenta->id)->count();

    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertOk();
    // La primera consulta de políticas crea la política base de la empresa: tampoco debe quedar en su bitácora.
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/politicas")->assertOk();
    $this->postJson("/api/v1/empresas/{$this->empresa->id}/turnos", ['nombre' => 'X'])->assertForbidden();

    expect(Auditoria::where('cuenta_id', $this->cuenta->id)->count())->toBe($bitacoraAntes)
        ->and(AccesoSoporte::count())->toBe(3)
        ->and(AccesoSoporte::first()->ruta)->toBe("/api/v1/empresas/{$this->empresa->id}/empleados")
        // El intento de cambio quedó registrado como rechazado.
        ->and(AccesoSoporte::where('metodo', 'POST')->value('codigo_respuesta'))->toBe(403);

    $this->getJson("/api/v1/sistema/cuentas/{$this->cuenta->id}/soporte")
        ->assertOk()
        ->assertJsonPath('data.0.usuario', 'Soporte IBS')
        ->assertJsonPath('data.0.consultas', 3);
});

it('el perfil indica el modo soporte y sólo permisos de consulta', function () {
    abrirSoporte()->assertCreated();
    $this->admin->olvidarAccesos();

    $perfil = $this->getJson('/api/v1/autenticacion/yo')->assertOk()
        ->assertJsonPath('data.soporte.cuenta.id', $this->cuenta->id)
        ->assertJsonPath('data.empresas.0.id', $this->empresa->id)
        ->json('data.empresas.0.permisos');

    expect($perfil)->toContain('empleados.ver')->not->toContain('empleados.crear')->not->toContain('*');
});

it('la sesión vence sola y también se puede cerrar', function () {
    abrirSoporte(30)->assertCreated();

    $this->travel(31)->minutes();
    $this->admin->olvidarAccesos();
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertNotFound();
    $this->getJson('/api/v1/autenticacion/yo')->assertJsonPath('data.soporte', null);

    abrirSoporte()->assertCreated();
    $this->admin->olvidarAccesos();
    $this->deleteJson('/api/v1/sistema/soporte')->assertNoContent();
    $this->admin->olvidarAccesos();
    $this->getJson("/api/v1/empresas/{$this->empresa->id}/empleados")->assertNotFound();
});

it('la sesión vale sólo en el inicio de sesión donde se abrió', function () {
    $navegadorA = $this->admin->createToken('a')->plainTextToken;
    $navegadorB = $this->admin->createToken('b')->plainTextToken;
    $comoA = fn () => tap($this, fn () => $this->app['auth']->forgetGuards())->withToken($navegadorA);
    $comoB = fn () => tap($this, fn () => $this->app['auth']->forgetGuards())->withToken($navegadorB);
    $empleados = "/api/v1/empresas/{$this->empresa->id}/empleados";
    $motivo = ['motivo' => 'El cliente reporta faltas que no le corresponden', 'minutos' => 60];

    $comoA()->postJson("/api/v1/sistema/cuentas/{$this->cuenta->id}/soporte", $motivo)->assertCreated();
    $comoA()->getJson($empleados)->assertOk();
    $comoB()->getJson($empleados)->assertNotFound();

    // Abrir o cerrar en B no toca la sesión de A.
    $comoB()->postJson("/api/v1/sistema/cuentas/{$this->cuenta->id}/soporte", $motivo)->assertCreated();
    $comoB()->deleteJson('/api/v1/sistema/soporte')->assertNoContent();
    $comoA()->getJson($empleados)->assertOk();
    $comoB()->getJson($empleados)->assertNotFound();
});

it('exige motivo y una duración permitida, y sólo lo abre el administrador del sistema', function () {
    $this->postJson("/api/v1/sistema/cuentas/{$this->cuenta->id}/soporte", ['motivo' => 'corto', 'minutos' => 45])
        ->assertStatus(422)->assertJsonValidationErrors(['motivo', 'minutos'], 'errores');

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());
    abrirSoporte()->assertForbidden();
});
