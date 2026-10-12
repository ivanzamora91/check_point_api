<?php

use App\Enums\EstatusCuenta;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Notifications\NotificacionVencimiento;
use Database\Seeders\PermisosSeeder;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-01-10 12:00:00');
    Notification::fake();

    $this->sistema = Usuario::factory()->sistema()->create();
    $this->plan = Plan::factory()->create(['limite_empresa' => 2]);
});

/** Alta de cuenta vía API como administrador del sistema. */
function crearCuentaPorApi(array $suscripcion = []): array
{
    Sanctum::actingAs(test()->sistema);

    return test()->postJson('/api/v1/sistema/cuentas', [
        'cuenta' => ['nombre' => 'Grupo Norte', 'correo_contacto' => 'contacto@norte.test'],
        'administrador' => ['nombre' => 'Ana Admin', 'correo' => 'ana@norte.test'],
        'suscripcion' => ['plan_id' => test()->plan->id, ...$suscripcion],
    ])->assertCreated()->json();
}

it('restringe las rutas de sistema al administrador del sistema', function () {
    $admin = Usuario::factory()->administradorCuenta()->create();
    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/sistema/cuentas')->assertForbidden();
    $this->getJson('/api/v1/sistema/tablero')->assertForbidden();
});

it('da de alta una cuenta con su administrador y una suscripción anual', function () {
    $respuesta = crearCuentaPorApi();

    expect($respuesta['data']['estatus'])->toBe('activa')
        ->and($respuesta['data']['vigencia']['fecha_vencimiento'])->toBe('2027-01-09')
        ->and($respuesta['contrasena_temporal'])->toMatch('/^[A-Za-z2-9]{4}-[A-Za-z2-9]{4}-[A-Za-z2-9]{4}$/');

    $admin = Usuario::where('correo', 'ana@norte.test')->first();
    expect($admin->esAdministradorCuenta())->toBeTrue()
        ->and($admin->debe_cambiar_contrasena)->toBeTrue();

    $this->postJson('/api/v1/autenticacion/inicio-sesion', [
        'usuario' => 'ana@norte.test',
        'contrasena' => $respuesta['contrasena_temporal'],
    ])->assertOk()->assertJsonPath('usuario.debe_cambiar_contrasena', true);
});

it('pasa a gracia al vencer y se suspende al terminar la gracia, cerrando sesiones', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];
    $empleado = Usuario::factory()->empleado('NOR0001')->create(['cuenta_id' => $cuentaId]);
    $empleado->createToken('movil');

    $this->travelTo('2027-01-10 08:00:00');
    $this->artisan('cuentas:revisar-vencimientos')->assertSuccessful();
    expect(Cuenta::find($cuentaId)->estatus)->toBe(EstatusCuenta::EnGracia)
        ->and($empleado->tokens()->count())->toBe(1);

    $this->travelTo('2027-01-25 08:00:00');
    $this->artisan('cuentas:revisar-vencimientos')->assertSuccessful();
    expect(Cuenta::find($cuentaId)->estatus)->toBe(EstatusCuenta::Suspendida)
        ->and($empleado->tokens()->count())->toBe(0);
});

it('renueva sin huecos si se paga dentro de la gracia', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];
    $this->travelTo('2027-01-15 08:00:00');
    $this->artisan('cuentas:revisar-vencimientos');

    Sanctum::actingAs($this->sistema);
    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suscripciones", ['plan_id' => $this->plan->id])
        ->assertCreated()
        ->assertJsonPath('data.fecha_inicio', '2027-01-10')
        ->assertJsonPath('data.fecha_vencimiento', '2028-01-09')
        ->assertJsonPath('cuenta.estatus', 'activa');
});

it('inicia la renovación hoy si la cuenta ya estaba suspendida', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];
    $this->travelTo('2027-03-01 08:00:00');
    $this->artisan('cuentas:revisar-vencimientos');

    Sanctum::actingAs($this->sistema);
    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suscripciones", ['plan_id' => $this->plan->id])
        ->assertCreated()
        ->assertJsonPath('data.fecha_inicio', '2027-03-01')
        ->assertJsonPath('cuenta.estatus', 'activa');
});

it('rechaza una renovación que se traslapa con la vigente', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];

    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suscripciones", [
        'plan_id' => $this->plan->id,
        'fecha_inicio' => '2026-06-01',
    ])->assertStatus(422)->assertJsonPath('codigo', 'SUSCRIPCION_TRASLAPADA');
});

it('mantiene la suspensión manual aunque la suscripción esté vigente, hasta reactivarla', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];

    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suspension", [])
        ->assertStatus(422)->assertJsonPath('codigo', 'VALIDACION');

    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suspension", ['motivo' => 'Uso indebido'])
        ->assertOk()->assertJsonPath('data.estatus', 'suspendida');

    $this->artisan('cuentas:revisar-vencimientos');
    expect(Cuenta::find($cuentaId)->estatus)->toBe(EstatusCuenta::Suspendida);

    Sanctum::actingAs($this->sistema);
    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/reactivacion")
        ->assertOk()->assertJsonPath('data.estatus', 'activa');
});

it('redacta el aviso de suspensión en español con las fechas', function () {
    $suscripcion = Suscripcion::factory()->create(['fecha_vencimiento' => '2026-01-05', 'dias_gracia' => 15]);

    $correo = (new NotificacionVencimiento($suscripcion->cuenta, $suscripcion, 'suspension', -5))
        ->toMail($this->sistema);

    expect($correo->subject)->toContain('fue suspendida')
        ->and((string) $correo->render())->toContain('05/01/2026');
});

it('envía cada recordatorio de vencimiento una sola vez', function () {
    $cuentaId = crearCuentaPorApi(['fecha_inicio' => '2025-01-21', 'fecha_vencimiento' => '2026-01-20'])['data']['id'];
    $admin = Usuario::where('correo', 'ana@norte.test')->first();

    $this->artisan('cuentas:revisar-vencimientos');
    $this->artisan('cuentas:revisar-vencimientos');

    Notification::assertSentToTimes($admin, NotificacionVencimiento::class, 1);
    Notification::assertSentOnDemand(NotificacionVencimiento::class);
    expect(Suscripcion::where('cuenta_id', $cuentaId)->first()->avisos()->pluck('tipo')->all())->toBe(['dias_15']);

    $this->travelTo('2026-01-19 08:00:00');
    $this->artisan('cuentas:revisar-vencimientos');
    Notification::assertSentToTimes($admin, NotificacionVencimiento::class, 2);
});

it('permite al administrador de cuenta ver su suscripción aun suspendida, pero no operar', function () {
    $cuentaId = crearCuentaPorApi()['data']['id'];
    $admin = Usuario::where('correo', 'ana@norte.test')->first();
    $admin->forceFill(['debe_cambiar_contrasena' => false])->save();

    Sanctum::actingAs($this->sistema);
    $this->postJson("/api/v1/sistema/cuentas/{$cuentaId}/suspension", ['motivo' => 'Prueba']);

    Sanctum::actingAs($admin->fresh());
    $this->getJson('/api/v1/cuenta/suscripcion')
        ->assertOk()
        ->assertJsonPath('cuenta.estatus', 'suspendida')
        ->assertJsonPath('plan.limite_empresa', 2);

    $this->postJson('/api/v1/cuenta/empresas', ['clave' => 'NOR', 'nombre' => 'Norte'])
        ->assertStatus(423)->assertJsonPath('codigo', 'CUENTA_SUSPENDIDA');
});

it('respeta el límite de empresas del plan', function () {
    crearCuentaPorApi();
    $admin = Usuario::where('correo', 'ana@norte.test')->first();
    $admin->forceFill(['debe_cambiar_contrasena' => false])->save();
    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/cuenta/empresas', ['clave' => 'nor1', 'nombre' => 'Norte'])
        ->assertCreated()->assertJsonPath('data.clave', 'NOR1');
    $this->postJson('/api/v1/cuenta/empresas', ['clave' => 'SUR1', 'nombre' => 'Sur'])->assertCreated();

    $this->postJson('/api/v1/cuenta/empresas', ['clave' => 'CEN1', 'nombre' => 'Centro'])
        ->assertStatus(422)->assertJsonPath('codigo', 'LIMITE_EMPRESAS');
});

it('no permite cambiar la clave de una empresa ni tocar empresas de otra cuenta', function () {
    crearCuentaPorApi();
    $admin = Usuario::where('correo', 'ana@norte.test')->first();
    $admin->forceFill(['debe_cambiar_contrasena' => false])->save();
    Sanctum::actingAs($admin);

    $empresaId = $this->postJson('/api/v1/cuenta/empresas', ['clave' => 'NOR1', 'nombre' => 'Norte'])->json('data.id');

    $this->putJson("/api/v1/cuenta/empresas/{$empresaId}", ['clave' => 'OTRA'])
        ->assertStatus(422)->assertJsonValidationErrors(['clave'], 'errores');

    $ajena = Empresa::factory()->create();
    $this->putJson("/api/v1/cuenta/empresas/{$ajena->id}", ['nombre' => 'Hackeada'])->assertNotFound();
});
