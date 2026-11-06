<?php

use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-02 15:00:00');

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create())->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['zona_horaria' => 'America/Mexico_City']);
    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";
    Sanctum::actingAs($this->admin);
});

/** Da de alta un agente y lo vincula; devuelve los encabezados con su credencial. */
function vincularAgente(string $nombre = 'PC de RH'): array
{
    $codigo = test()->postJson(test()->base.'/agentes-microsip', ['nombre' => $nombre])->assertCreated()->json('codigo');
    $token = test()->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => $codigo, 'nombre_equipo' => 'RH-01', 'version' => '0.4.0'])
        ->assertCreated()->json('token');

    return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
}

function ordenExportar(array $cambios = []): array
{
    return [
        'tipo' => 'exportar',
        'nomina_id' => 2511015,
        'empleados' => [
            ['empleado_id' => 30268, 'faltas' => ['dias' => 1, 'minutos' => 0]],
            ['empleado_id' => 39147, 'faltas' => ['dias' => 0, 'minutos' => 30], 'conceptos_desactivados' => [10379]],
            ['empleado_id' => 10794, 'vacaciones' => [['fecha_inicial' => '2025-11-17', 'fecha_final' => '2025-11-18', 'dias' => 2]]],
        ],
        ...$cambios,
    ];
}

it('vincula un agente con un código de un solo uso y lo muestra en línea con su latido', function () {
    $alta = $this->postJson("{$this->base}/agentes-microsip", ['nombre' => 'PC de RH'])
        ->assertCreated()->assertJsonPath('data.vinculado', false)->assertJsonPath('data.en_linea', false);
    $codigo = $alta->json('codigo');
    expect($codigo)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/');

    $token = $this->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => strtolower($codigo), 'nombre_equipo' => 'RH-01', 'version' => '0.4.0'])
        ->assertCreated()->assertJsonPath('agente.empresa.id', $this->empresa->id)->json('token');
    $this->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => $codigo])->assertStatus(422)->assertJsonPath('codigo', 'CODIGO_INVALIDO');

    $this->app['auth']->forgetGuards();
    $agente = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    $this->postJson('/api/v1/agente-microsip/latido', ['version' => '0.4.1'], $agente)->assertOk()->assertJsonPath('data.nombre', 'PC de RH');

    Sanctum::actingAs($this->admin);
    $this->getJson("{$this->base}/agentes-microsip")
        ->assertOk()
        ->assertJsonPath('data.0.vinculado', true)
        ->assertJsonPath('data.0.en_linea', true)
        ->assertJsonPath('data.0.nombre_equipo', 'RH-01')
        ->assertJsonPath('data.0.version', '0.4.1');

    // Sin latido por más de media hora deja de verse en línea.
    $this->travel(31)->minutes();
    $this->getJson("{$this->base}/agentes-microsip")->assertJsonPath('data.0.en_linea', false);

    // Desactivado, su credencial deja de servir.
    $this->putJson("{$this->base}/agentes-microsip/{$alta->json('data.id')}", ['activo' => false])->assertOk()->assertJsonPath('data.vinculado', false);
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/agente-microsip/latido', [], $agente)->assertStatus(401)->assertJsonPath('codigo', 'AGENTE_NO_AUTORIZADO');
});

it('el agente toma una orden una sola vez, ejecuta lo que dice Kron y reporta el resultado', function () {
    $agente = vincularAgente();

    $orden = $this->postJson("{$this->base}/ordenes-microsip", ordenExportar())
        ->assertCreated()->assertJsonPath('data.estatus', 'pendiente');
    $codigo = $orden->json('codigo');
    $id = $orden->json('data.id');
    expect(OrdenMicrosip::find($id)->codigo_hash)->not->toBe($codigo); // sólo se guarda el hash

    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $codigo], $agente)
        ->assertOk()
        ->assertJsonPath('data.tipo', 'exportar')
        ->assertJsonPath('data.nomina_id', 2511015)
        ->assertJsonPath('data.contenido.nomina_id', 2511015)
        ->assertJsonPath('data.contenido.empleados.1.conceptos_desactivados.0', 10379)
        ->assertJsonPath('data.contenido.empleados.2.vacaciones.0.dias', 2)
        ->assertJsonPath('data.solicitado_por', $this->admin->nombre);

    // El mismo código no sirve dos veces.
    $this->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $codigo], $agente)
        ->assertStatus(422)->assertJsonPath('codigo', 'ORDEN_INVALIDA');

    $this->postJson("/api/v1/agente-microsip/ordenes/{$id}/resultado", [
        'exito' => true, 'resultado' => ['excepciones_escritas' => 3],
    ], $agente)->assertOk()->assertJsonPath('data.estatus', 'completada');
    $this->postJson("/api/v1/agente-microsip/ordenes/{$id}/resultado", ['exito' => true], $agente)
        ->assertStatus(422)->assertJsonPath('codigo', 'ORDEN_INVALIDA');

    Sanctum::actingAs($this->admin);
    $this->getJson("{$this->base}/ordenes-microsip/{$id}")
        ->assertOk()
        ->assertJsonPath('data.estatus', 'completada')
        ->assertJsonPath('data.agente.nombre', 'PC de RH')
        ->assertJsonPath('data.resultado.excepciones_escritas', 3);
});

it('una orden vence a los pocos minutos y sólo la toma un agente de la misma empresa', function () {
    $otraEmpresa = Empresa::factory()->for($this->cuenta)->create();
    $agente = vincularAgente();

    $codigoOtra = $this->postJson("/api/v1/empresas/{$otraEmpresa->id}/agentes-microsip", ['nombre' => 'Otra PC'])->assertCreated()->json('codigo');
    $tokenOtra = $this->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => $codigoOtra])->assertCreated()->json('token');
    $agenteOtra = ['Authorization' => "Bearer {$tokenOtra}", 'Accept' => 'application/json'];

    $codigo = $this->postJson("{$this->base}/ordenes-microsip", ['tipo' => 'revertir', 'nomina_id' => 2511015])->assertCreated()->json('codigo');

    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $codigo], $agenteOtra)
        ->assertStatus(422)->assertJsonPath('codigo', 'ORDEN_INVALIDA');

    $this->travel(OrdenMicrosip::MINUTOS_VIGENCIA + 1)->minutes();
    $this->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $codigo], $agente)
        ->assertStatus(422)->assertJsonPath('codigo', 'ORDEN_INVALIDA');

    Sanctum::actingAs($this->admin);
    $this->getJson("{$this->base}/ordenes-microsip")->assertOk()->assertJsonPath('data.0.estatus', 'vencida');
});

it('valida el contenido de la orden antes de entregarla al agente', function () {
    $this->postJson("{$this->base}/ordenes-microsip", ordenExportar([
        'septimo_con_vacaciones' => 'medio',
        'empleados' => [
            ['empleado_id' => 1, 'faltas' => ['dias' => 9, 'minutos' => 0]],
            ['empleado_id' => 1, 'vacaciones' => [['fecha_inicial' => '2025-11-18', 'fecha_final' => '2025-11-17', 'dias' => 2]]],
        ],
    ]))->assertStatus(422)->assertJsonValidationErrors([
        'septimo_con_vacaciones', 'empleados.0.faltas.dias', 'empleados.0.empleado_id', 'empleados.1.vacaciones.0.fecha_final',
    ], 'errores');

    $this->postJson("{$this->base}/ordenes-microsip", ['tipo' => 'exportar', 'nomina_id' => 5])
        ->assertStatus(422)->assertJsonValidationErrors(['empleados'], 'errores');
});

it('un agente deja de funcionar si la cuenta se suspende', function () {
    $agente = vincularAgente();
    $this->postJson('/api/v1/agente-microsip/latido', [], $agente)->assertOk();

    $this->cuenta->update(['estatus' => 'suspendida']);
    $this->postJson('/api/v1/agente-microsip/latido', [], $agente)->assertStatus(423)->assertJsonPath('codigo', 'CUENTA_SUSPENDIDA');
});

it('RH exporta a Microsip pero sólo quien administra la integración vincula agentes', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    Sanctum::actingAs($rh);

    $this->getJson("{$this->base}/agentes-microsip")->assertForbidden();
    $this->postJson("{$this->base}/agentes-microsip", ['nombre' => 'PC'])->assertForbidden();
    $this->postJson("{$this->base}/ordenes-microsip", ordenExportar())->assertCreated();

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);
    $this->postJson("{$this->base}/ordenes-microsip", ordenExportar())->assertForbidden();
});
