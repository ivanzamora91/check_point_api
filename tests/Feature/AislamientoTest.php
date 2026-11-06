<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Servicios\ServicioCredenciales;
use Database\Seeders\PermisosSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * Aislamiento entre clientes: nadie debe ver ni tocar datos de otra cuenta, de otra empresa de su cuenta
 * vía rutas cruzadas, ni fuera de su ámbito o de su tipo de usuario.
 */
beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-04 18:00:00');

    $cuenta = fn () => tap(Cuenta::factory()->create(), fn ($c) => Suscripcion::factory()->for($c)
        ->for(Plan::factory()->create(['limite_empleado' => 50, 'limite_empresa' => 5]))->create());

    $this->cuentaA = $cuenta();
    $this->empresaA = Empresa::factory()->for($this->cuentaA)->create();
    $this->empresaA2 = Empresa::factory()->for($this->cuentaA)->create();
    $this->adminA = Usuario::factory()->for($this->cuentaA)->administradorCuenta()->create();

    $this->cuentaB = $cuenta();
    $this->empresaB = Empresa::factory()->for($this->cuentaB)->create();
    $this->adminB = Usuario::factory()->for($this->cuentaB)->administradorCuenta()->create();

    // Datos en la empresa A para que haya registros que proteger.
    Sanctum::actingAs($this->adminA);
    $this->departamentoA = Departamento::factory()->for($this->empresaA)->create();
    $this->empleadoA = Empleado::find($this->postJson("/api/v1/empresas/{$this->empresaA->id}/empleados", [
        'numero_empleado' => '1', 'nombre' => 'Ana', 'apellido_paterno' => 'A', 'fecha_alta' => '2026-01-01', 'departamento_id' => $this->departamentoA->id,
    ])->json('data.id'));
    $this->eventoA = $this->postJson("/api/v1/empresas/{$this->empresaA->id}/eventos-asistencia", [
        'empleado_id' => $this->empleadoA->id, 'tipo' => 'entrada', 'fecha_hora' => '2026-03-02 08:00', 'motivo' => 'Prueba',
    ])->json('data.id');
    $this->turnoA = $this->postJson("/api/v1/empresas/{$this->empresaA->id}/turnos", [
        'nombre' => 'Oficina',
        'dias' => array_map(fn ($d) => ['dia_semana' => $d, 'es_laboral' => $d <= 5, 'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null], range(1, 7)),
    ])->json('data.id');
    $this->kioscoA = $this->postJson("/api/v1/empresas/{$this->empresaA->id}/kioscos", ['nombre' => 'Entrada'])->json('data.id');
});

/** Rutas GET de empresa cuyos parámetros son sólo la empresa y, si acaso, un empleado. */
function rutasDeEmpresa(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && Str::startsWith($r->uri(), 'api/v1/empresas/{empresa}'))
        ->filter(fn ($r) => array_diff($r->parameterNames(), ['empresa', 'empleado']) === [])
        ->map(fn ($r) => $r->uri())
        ->values()
        ->all();
}

it('nadie de otra cuenta llega a ninguna ruta de una empresa ajena', function () {
    $rutas = rutasDeEmpresa();
    expect(count($rutas))->toBeGreaterThan(25);

    Sanctum::actingAs($this->adminB);
    foreach ($rutas as $uri) {
        $url = str_replace(['{empresa}', '{empleado}'], [(string) $this->empresaA->id, (string) $this->empleadoA->id], $uri);
        $estado = $this->getJson('/'.$url)->status();
        expect($estado)->toBe(404, "{$uri} respondió {$estado} a un usuario de otra cuenta");
    }

    // Tampoco por las rutas de su propia cuenta ve datos de la otra.
    expect(collect($this->getJson('/api/v1/cuenta/empresas')->json('data'))->pluck('id')->all())->toBe([$this->empresaB->id]);
    $this->getJson('/api/v1/cuenta/reportes/checadas?desde=2026-03-01&hasta=2026-03-04')->assertOk()->assertJsonCount(0, 'filas');
});

it('el administrador del sistema opera la plataforma pero no ve ni toca datos de las empresas clientes', function () {
    Sanctum::actingAs(Usuario::factory()->sistema()->create());

    foreach (rutasDeEmpresa() as $uri) {
        $url = str_replace(['{empresa}', '{empleado}'], [(string) $this->empresaA->id, (string) $this->empleadoA->id], $uri);
        $estado = $this->getJson('/'.$url)->status();
        expect($estado)->toBe(404, "{$uri} respondió {$estado} al administrador del sistema");
    }
    $this->putJson("/api/v1/empresas/{$this->empresaA->id}/turnos/{$this->turnoA}", ['nombre' => 'Cambiado'])->assertNotFound();
    $this->postJson("/api/v1/empresas/{$this->empresaA->id}/empleados", [
        'numero_empleado' => '9', 'nombre' => 'X', 'apellido_paterno' => 'Y', 'fecha_alta' => '2026-03-01',
    ])->assertNotFound();

    // Lo suyo sigue funcionando: tablero global, cuentas y planes.
    $this->getJson('/api/v1/sistema/tablero')->assertOk();
    $this->getJson('/api/v1/sistema/cuentas')->assertOk();
    $this->getJson("/api/v1/sistema/cuentas/{$this->cuentaA->id}")->assertOk();
    $this->getJson('/api/v1/sistema/planes')->assertOk();
    $this->getJson('/api/v1/autenticacion/yo')->assertOk()->assertJsonPath('data.empresas', []);
});

it('un registro de una empresa no se alcanza por la ruta de otra empresa de la misma cuenta', function () {
    $a = $this->empresaA->id;
    $a2 = $this->empresaA2->id;

    // Sí existen en su empresa…
    $this->getJson("/api/v1/empresas/{$a}/empleados/{$this->empleadoA->id}")->assertOk();

    // …pero no a través de la otra.
    $this->getJson("/api/v1/empresas/{$a2}/empleados/{$this->empleadoA->id}")->assertNotFound();
    $this->getJson("/api/v1/empresas/{$a2}/empleados/{$this->empleadoA->id}/politica-efectiva")->assertNotFound();
    $this->getJson("/api/v1/empresas/{$a2}/empleados/{$this->empleadoA->id}/jornadas")->assertNotFound();
    $this->postJson("/api/v1/empresas/{$a2}/eventos-asistencia/{$this->eventoA}/anulacion", ['motivo' => 'x'])->assertNotFound();
    $this->putJson("/api/v1/empresas/{$a2}/turnos/{$this->turnoA}", ['nombre' => 'Robado'])->assertNotFound();
    $this->putJson("/api/v1/empresas/{$a2}/kioscos/{$this->kioscoA}", ['activo' => false])->assertNotFound();
    $this->postJson("/api/v1/empresas/{$a2}/eventos-asistencia", [
        'empleado_id' => $this->empleadoA->id, 'tipo' => 'salida', 'fecha_hora' => '2026-03-02 17:00', 'motivo' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors(['empleado_id'], 'errores');
});

it('un empleado sólo usa sus propias rutas', function () {
    app(ServicioCredenciales::class)->generarParaEmpleado($this->empleadoA, false, $this->adminA);
    Sanctum::actingAs($this->empleadoA->refresh()->usuario);

    foreach (['empleados', 'jornadas', 'eventos-asistencia', 'reportes', 'tablero', 'kioscos', 'politicas'] as $recurso) {
        expect($this->getJson("/api/v1/empresas/{$this->empresaA->id}/{$recurso}")->status())->toBeIn([403, 404]);
    }
    $this->getJson('/api/v1/cuenta/empresas')->assertForbidden();
    $this->getJson('/api/v1/mi/asistencia')->assertOk();
});

it('un usuario con ámbito no ve empleados de otros departamentos ni por su id', function () {
    $otro = Departamento::factory()->for($this->empresaA)->create();
    $supervisor = Usuario::factory()->for($this->cuentaA)->create();
    asignarRol($supervisor, 'supervisor', $this->empresaA);
    $supervisor->ambitos()->create(['empresa_id' => $this->empresaA->id, 'tipo' => 'departamento', 'referencia_id' => $otro->id]);
    Sanctum::actingAs($supervisor);

    $this->getJson("/api/v1/empresas/{$this->empresaA->id}/empleados/{$this->empleadoA->id}")->assertNotFound();
    $this->getJson("/api/v1/empresas/{$this->empresaA->id}/empleados/{$this->empleadoA->id}/jornadas")->assertNotFound();
    $this->getJson("/api/v1/empresas/{$this->empresaA->id}/eventos-asistencia")->assertOk()->assertJsonCount(0, 'data');
});

it('los tokens de sesión vencen', function () {
    $token = $this->adminA->createToken('prueba')->plainTextToken;
    $this->app['auth']->forgetGuards();

    $this->getJson('/api/v1/autenticacion/yo', ['Authorization' => "Bearer {$token}"])->assertOk();

    $this->travel(config('sanctum.expiration') + 1)->minutes();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/autenticacion/yo', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
});

it('la API responde con encabezados de seguridad', function () {
    $this->getJson('/api/v1/autenticacion/yo')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});
