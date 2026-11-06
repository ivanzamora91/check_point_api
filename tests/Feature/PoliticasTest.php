<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Puesto;
use App\Models\Suscripcion;
use App\Models\UbicacionLaboral;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-10 12:00:00');

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create();
    $this->ventas = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Ventas']);
    $this->planta = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    $this->chofer = Puesto::factory()->for($this->empresa)->create(['nombre' => 'Chofer']);
    $this->base = "/api/v1/empresas/{$this->empresa->id}";

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());

    $this->empleado = $this->postJson("{$this->base}/empleados", [
        'numero_empleado' => '1', 'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'fecha_alta' => '2026-01-01',
        'departamento_id' => $this->ventas->id, 'puesto_id' => $this->chofer->id,
    ])->json('data.id');
});

function efectiva(?string $fecha = null): array
{
    $consulta = $fecha ? "?fecha={$fecha}" : '';

    return test()->getJson(test()->base.'/empleados/'.test()->empleado.'/politica-efectiva'.$consulta)->assertOk()->json('data');
}

function politicaEmpresaId(): int
{
    return collect(test()->getJson(test()->base.'/politicas')->json('data'))->firstWhere('nivel', 'empresa')['id'];
}

it('crea la política base de la empresa y la aplica a todos', function () {
    $politica = efectiva();

    expect($politica['metodos'])->toBe(['boton', 'gps'])
        ->and($politica['reglas']['modalidad_comida'])->toBe('sin_descuento')
        ->and(array_unique(array_values($politica['origen'])))->toBe(['empresa']);
});

it('hereda campo por campo del nivel más específico al más general', function () {
    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'departamento', 'referencia_id' => $this->ventas->id,
        'permite_facial' => true, 'modalidad_comida' => 'por_checada',
    ])->assertCreated();

    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'permite_gps' => false,
    ])->assertCreated();

    $politica = efectiva();

    expect($politica['metodos'])->toBe(['boton', 'facial'])
        ->and($politica['origen']['permite_facial'])->toBe('departamento')
        ->and($politica['origen']['permite_gps'])->toBe('empleado')
        ->and($politica['origen']['permite_boton'])->toBe('empresa')
        ->and($politica['reglas']['modalidad_comida'])->toBe('por_checada');
});

it('no deja que un nivel relaje la prueba de vida ni la precisión exigidas por otro', function () {
    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'puesto', 'referencia_id' => $this->chofer->id, 'requiere_prueba_vida' => true, 'precision_maxima_metro' => 50,
    ])->assertCreated();
    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'requiere_prueba_vida' => false, 'precision_maxima_metro' => 300,
    ])->assertCreated();

    $politica = efectiva();

    expect($politica['reglas']['requiere_prueba_vida'])->toBeTrue()
        ->and($politica['origen']['requiere_prueba_vida'])->toBe('puesto')
        ->and($politica['reglas']['precision_maxima_metro'])->toBe(50);
});

it('versiona por fecha: lo pasado conserva sus reglas y no se puede cambiar hacia atrás', function () {
    $id = politicaEmpresaId();
    $base = efectiva()['reglas'];

    $this->putJson("{$this->base}/politicas/{$id}", [...$base, 'permite_facial' => true, 'fecha_inicio_vigencia' => '2026-04-01'])
        ->assertOk()
        ->assertJsonPath('data.programada.fecha_inicio_vigencia', '2026-04-01')
        ->assertJsonPath('data.vigente.permite_facial', false);

    expect(efectiva('2026-03-31')['metodos'])->toBe(['boton', 'gps'])
        ->and(efectiva('2026-04-01')['metodos'])->toBe(['boton', 'gps', 'facial']);

    // Corregir el cambio programado para el mismo día no crea otra versión.
    $this->putJson("{$this->base}/politicas/{$id}", [...$base, 'permite_kiosco' => true, 'fecha_inicio_vigencia' => '2026-04-01'])
        ->assertOk()
        ->assertJsonCount(2, 'data.historial');

    $this->putJson("{$this->base}/politicas/{$id}", [...$base, 'fecha_inicio_vigencia' => '2026-03-01'])
        ->assertStatus(422)->assertJsonPath('codigo', 'FECHA_PASADA');

    $this->putJson("{$this->base}/politicas/{$id}", [...$base, 'permite_gps' => null])
        ->assertStatus(422)->assertJsonPath('codigo', 'POLITICA_INCOMPLETA');
});

it('usa la política del departamento en el que estaba el empleado en cada fecha', function () {
    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'departamento', 'referencia_id' => $this->ventas->id, 'permite_facial' => true,
    ]);
    $this->postJson("{$this->base}/empleados/{$this->empleado}/asignaciones", [
        'departamento_id' => $this->planta->id, 'puesto_id' => $this->chofer->id, 'fecha_inicio' => '2026-03-15',
    ])->assertCreated();

    expect(efectiva('2026-03-12')['metodos'])->toContain('facial')
        ->and(efectiva('2026-03-20')['metodos'])->not->toContain('facial');
});

it('restringe la ubicación a las ubicaciones elegidas', function () {
    $oficina = UbicacionLaboral::factory()->for($this->empresa)->create();

    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'departamento', 'referencia_id' => $this->ventas->id, 'restringe_ubicacion' => true,
    ])->assertStatus(422)->assertJsonPath('codigo', 'SIN_UBICACIONES');

    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'departamento', 'referencia_id' => $this->ventas->id, 'restringe_ubicacion' => true, 'ubicacion_ids' => [$oficina->id],
    ])->assertCreated();

    expect(collect(efectiva()['ubicaciones'])->pluck('id')->all())->toBe([$oficina->id]);
});

it('al terminar una excepción el nivel vuelve a heredar sin alterar el pasado', function () {
    $id = $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'permite_gps' => false,
    ])->json('data.id');

    $this->travelTo('2026-03-20 12:00:00');
    $this->deleteJson("{$this->base}/politicas/{$id}")->assertNoContent();

    expect(efectiva('2026-03-15')['metodos'])->toBe(['boton'])
        ->and(efectiva('2026-03-20')['metodos'])->toBe(['boton', 'gps']);
});

it('cancela el cambio programado y la versión anterior sigue rigiendo', function () {
    $id = politicaEmpresaId();
    $base = efectiva()['reglas'];

    $this->putJson("{$this->base}/politicas/{$id}", [...$base, 'permite_facial' => true, 'fecha_inicio_vigencia' => '2026-04-01'])->assertOk();

    $this->deleteJson("{$this->base}/politicas/{$id}/programada")
        ->assertOk()
        ->assertJsonPath('data.programada', null)
        ->assertJsonPath('data.vigente.fecha_fin_vigencia', null)
        ->assertJsonCount(1, 'data.historial');

    expect(efectiva('2026-04-15')['metodos'])->toBe(['boton', 'gps']);

    $this->deleteJson("{$this->base}/politicas/{$id}/programada")
        ->assertStatus(422)->assertJsonPath('codigo', 'SIN_CAMBIO_PROGRAMADO');

    // Una excepción que sólo existía como cambio programado desaparece.
    $excepcion = $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'permite_gps' => false, 'fecha_inicio_vigencia' => '2026-04-01',
    ])->assertCreated()->json('data.id');

    $this->deleteJson("{$this->base}/politicas/{$excepcion}/programada")->assertOk()->assertJsonPath('data', null);
    $this->assertDatabaseMissing('politicas_asistencia', ['id' => $excepcion]);
});

it('una excepción terminada deja de listarse y se puede volver a crear', function () {
    $id = $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'permite_gps' => false,
    ])->json('data.id');

    $this->travelTo('2026-03-20 12:00:00');
    $this->deleteJson("{$this->base}/politicas/{$id}")->assertNoContent();

    expect(collect($this->getJson("{$this->base}/politicas")->json('data'))->pluck('nivel')->all())->toBe(['empresa']);

    $this->postJson("{$this->base}/politicas", [
        'nivel' => 'empleado', 'referencia_id' => $this->empleado, 'permite_gps' => false, 'fecha_inicio_vigencia' => '2026-03-25',
    ])->assertCreated()->assertJsonPath('data.programada.version', 2);

    // El periodo terminado no se reabre: entre el fin y el nuevo inicio vuelve a heredar.
    expect(efectiva('2026-03-15')['metodos'])->toBe(['boton'])
        ->and(efectiva('2026-03-22')['metodos'])->toBe(['boton', 'gps'])
        ->and(efectiva('2026-03-26')['metodos'])->toBe(['boton']);
});

it('recursos humanos consulta políticas pero no las modifica', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    Sanctum::actingAs($rh);

    $this->getJson("{$this->base}/politicas")->assertOk();
    $this->postJson("{$this->base}/politicas", ['nivel' => 'empleado', 'referencia_id' => $this->empleado])->assertForbidden();
});
