<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\LoteCredenciales;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use App\Servicios\ServicioCredenciales;
use Database\Seeders\PermisosSeeder;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    Storage::fake('local');

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['clave' => 'NOR']);
    $this->produccion = Departamento::factory()->for($this->empresa)->create();
    $this->almacen = Departamento::factory()->for($this->empresa)->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";

    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    Sanctum::actingAs($this->admin);
});

function empleadoEn(Departamento $departamento, string $numero): int
{
    return test()->postJson(test()->base.'/empleados', [
        'numero_empleado' => $numero,
        'nombre' => 'Ana',
        'apellido_paterno' => 'Ruiz',
        'fecha_alta' => '2026-01-15',
        'departamento_id' => $departamento->id,
    ])->assertCreated()->json('data.id');
}

/** Contraseñas en claro del lote (lo mismo que trae el PDF/Excel). */
function credencialesDe(int $loteId): array
{
    return collect(app(ServicioCredenciales::class)->resultados(LoteCredenciales::find($loteId)))->keyBy('numero_empleado')->all();
}

it('genera credenciales para quien no tiene y el empleado puede entrar con ellas', function () {
    empleadoEn($this->produccion, '0001');
    empleadoEn($this->produccion, '0002');

    $lote = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'sin_credencial'])
        ->assertStatus(202)
        ->assertJsonPath('data.total', 2)
        ->json('data');

    expect($lote['estatus'])->toBe('completado')->and($lote['disponible'])->toBeTrue();

    $credencial = credencialesDe($lote['id'])['0001'];
    expect($credencial['codigo'])->toBe('NOR-0001')
        ->and($credencial['contrasena'])->toMatch('/^[A-Z][a-z]+\d{4}$/');

    $usuario = Empleado::where('numero_empleado', '0001')->first()->usuario;
    expect($usuario->tipo->value)->toBe('empleado')
        ->and($usuario->debe_cambiar_contrasena)->toBeTrue()
        ->and($usuario->tienePermiso('asistencia.checar', $this->empresa))->toBeTrue()
        ->and($usuario->tienePermiso('empleados.ver', $this->empresa))->toBeFalse();

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'nor-0001', 'contrasena' => $credencial['contrasena']])
        ->assertOk()
        ->assertJsonPath('usuario.empleado.numero_empleado', '0001')
        ->assertJsonPath('usuario.debe_cambiar_contrasena', true);

    // Ya todos tienen: un segundo lote "sin credencial" no abarca a nadie.
    $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'sin_credencial'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SIN_EMPLEADOS');
});

it('regenera contraseñas: la anterior deja de servir y se cierran sus sesiones', function () {
    empleadoEn($this->produccion, '0001');
    $primero = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos'])->json('data.id');
    $anterior = credencialesDe($primero)['0001']['contrasena'];
    $usuario = Empleado::first()->usuario;
    $usuario->createToken('movil');

    $segundo = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos', 'requiere_cambio_contrasena' => false])
        ->json('data.id');
    $nueva = credencialesDe($segundo)['0001']['contrasena'];

    expect($usuario->tokens()->count())->toBe(0)
        ->and(Usuario::where('codigo_acceso', 'NOR-0001')->count())->toBe(1)
        ->and($usuario->fresh()->debe_cambiar_contrasena)->toBeFalse();

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'NOR-0001', 'contrasena' => $anterior])->assertStatus(422);
    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'NOR-0001', 'contrasena' => $nueva])->assertOk();
});

it('excluye bajas y respeta departamento y ámbito de quien genera', function () {
    empleadoEn($this->produccion, '0001');
    empleadoEn($this->almacen, '0002');
    $baja = empleadoEn($this->produccion, '0003');
    $this->postJson("{$this->base}/empleados/{$baja}/baja", ['fecha' => '2026-02-01', 'motivo' => 'Renuncia']);

    $lote = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'departamento', 'departamento_id' => $this->produccion->id])
        ->json('data.id');
    expect(array_keys(credencialesDe($lote)))->toBe(['0001']);

    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    $rh->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => UsuarioAmbito::DEPARTAMENTO, 'referencia_id' => $this->almacen->id]);
    Sanctum::actingAs($rh);

    $lote = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos'])->json('data.id');
    expect(array_keys(credencialesDe($lote)))->toBe(['0002']);
});

it('genera el PDF de tarjetas y el Excel mientras el lote está vigente', function () {
    empleadoEn($this->produccion, '0001');
    $lote = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos'])->json('data.id');

    $pdf = $this->get("{$this->base}/lotes-credenciales/{$lote}/pdf")->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf')
        ->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF');

    $this->get("{$this->base}/lotes-credenciales/{$lote}/excel")
        ->assertOk()
        ->assertDownload("credenciales_NOR_{$lote}.xlsx");
});

it('borra las contraseñas al vencer el lote', function () {
    empleadoEn($this->produccion, '0001');
    $lote = $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos'])->json('data.id');
    $ruta = LoteCredenciales::find($lote)->archivo_ruta;

    $this->travel(49)->hours();
    $this->artisan('credenciales:purgar')->assertSuccessful();

    Storage::disk('local')->assertMissing($ruta);
    $this->getJson("{$this->base}/lotes-credenciales/{$lote}")->assertJsonPath('data.disponible', false);
    $this->getJson("{$this->base}/lotes-credenciales/{$lote}/excel")
        ->assertStatus(410)->assertJsonPath('codigo', 'LOTE_NO_DISPONIBLE');
});

it('genera el acceso de un solo empleado y rechaza bajas y usuarios sin permiso', function () {
    $id = empleadoEn($this->produccion, '0001');

    $respuesta = $this->postJson("{$this->base}/empleados/{$id}/credencial")
        ->assertOk()
        ->assertJsonPath('codigo_acceso', 'NOR-0001');

    $this->postJson('/api/v1/autenticacion/inicio-sesion', ['usuario' => 'NOR-0001', 'contrasena' => $respuesta->json('contrasena')])
        ->assertOk();

    $this->postJson("{$this->base}/empleados/{$id}/baja", ['fecha' => '2026-02-01', 'motivo' => 'Renuncia']);
    $this->postJson("{$this->base}/empleados/{$id}/credencial")->assertStatus(422)->assertJsonPath('codigo', 'EMPLEADO_DE_BAJA');

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);
    $this->postJson("{$this->base}/lotes-credenciales", ['alcance' => 'todos'])->assertForbidden();
});
