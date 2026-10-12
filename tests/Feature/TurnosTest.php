<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-02 09:00:00'); // lunes

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create();
    $this->departamento = Departamento::factory()->for($this->empresa)->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";

    Sanctum::actingAs(Usuario::factory()->for($this->cuenta)->administradorCuenta()->create());

    $this->empleado = nuevoEmpleado('1');
});

function nuevoEmpleado(string $numero): int
{
    return test()->postJson(test()->base.'/empleados', [
        'numero_empleado' => $numero, 'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'fecha_alta' => '2026-01-01',
        'departamento_id' => test()->departamento->id,
    ])->json('data.id');
}

/** Turno con el mismo horario en los días indicados (1 = lunes … 7 = domingo). */
function crearTurno(string $nombre, string $entrada, string $salida, array $dias = [1, 2, 3, 4, 5], array $pausas = []): int
{
    return test()->postJson(test()->base.'/turnos', [
        'nombre' => $nombre,
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d,
            'es_laboral' => in_array($d, $dias, true),
            'hora_entrada' => in_array($d, $dias, true) ? $entrada : null,
            'hora_salida' => in_array($d, $dias, true) ? $salida : null,
        ], range(1, 7)),
        'pausas' => $pausas,
    ])->assertCreated()->json('data.id');
}

function calendario(string $desde, string $hasta, ?int $empleado = null): array
{
    $empleado ??= test()->empleado;

    return collect(test()->getJson(test()->base."/empleados/{$empleado}/calendario?desde={$desde}&hasta={$hasta}")->assertOk()->json('data'))
        ->keyBy('fecha')->all();
}

function asignar(array $datos, ?int $empleado = null): TestResponse
{
    return test()->postJson(test()->base.'/empleados/'.($empleado ?? test()->empleado).'/turnos', $datos);
}

it('programa un turno fijo con comida no pagada y descansos de fin de semana', function () {
    $turno = crearTurno('Oficina', '08:00', '17:00', pausas: [
        ['nombre' => 'Comida', 'hora_inicio' => '13:00', 'duracion_minuto' => 60, 'es_pagada' => false, 'requiere_checada' => true],
    ]);
    asignar(['turno_id' => $turno, 'fecha_inicio' => '2026-03-02'])->assertCreated();

    $dias = calendario('2026-03-02', '2026-03-08');

    expect($dias['2026-03-02']['tipo'])->toBe('laboral')
        ->and($dias['2026-03-02']['entrada'])->toBe('2026-03-02T08:00:00-06:00')
        ->and($dias['2026-03-02']['minutos_programados'])->toBe(480)
        ->and($dias['2026-03-07']['tipo'])->toBe('descanso')
        ->and($dias['2026-03-02']['origen'])->toBe('turno_fijo');
});

it('trata el turno nocturno como una sola jornada que termina al día siguiente', function () {
    asignar(['turno_id' => crearTurno('Noche', '22:00', '06:00'), 'fecha_inicio' => '2026-03-02']);

    $lunes = calendario('2026-03-02', '2026-03-02')['2026-03-02'];

    expect($lunes['entrada'])->toBe('2026-03-02T22:00:00-06:00')
        ->and($lunes['salida'])->toBe('2026-03-03T06:00:00-06:00')
        ->and($lunes['cruza_medianoche'])->toBeTrue()
        ->and($lunes['minutos_programados'])->toBe(480);
});

it('alterna turnos por semana y por día en las rotaciones', function () {
    $manana = crearTurno('Mañana', '06:00', '14:00');
    $tarde = crearTurno('Tarde', '14:00', '22:00');
    $semanal = $this->postJson("{$this->base}/rotaciones", ['nombre' => 'Mañana/Tarde', 'unidad' => 'semana', 'pasos' => [$manana, $tarde]])
        ->assertCreated()->json('data.id');

    // Asignada un miércoles: la semana en curso es el paso 1 y el siguiente lunes cambia.
    asignar(['rotacion_id' => $semanal, 'fecha_inicio' => '2026-03-04'])->assertCreated();
    $dias = calendario('2026-03-04', '2026-03-16');
    expect($dias['2026-03-04']['turno']['nombre'])->toBe('Mañana')
        ->and($dias['2026-03-09']['turno']['nombre'])->toBe('Tarde')
        ->and($dias['2026-03-16']['turno']['nombre'])->toBe('Mañana');

    // 12x36: un día trabaja, uno descansa, sin importar el día de la semana.
    $docenas = crearTurno('12 horas', '07:00', '19:00', range(1, 7));
    $diaria = $this->postJson("{$this->base}/rotaciones", ['nombre' => '12x36', 'unidad' => 'dia', 'pasos' => [$docenas, null]])->json('data.id');
    $otro = nuevoEmpleado('2');
    asignar(['rotacion_id' => $diaria, 'posicion_inicial' => 1, 'fecha_inicio' => '2026-03-02'], $otro)->assertCreated();

    $dias = calendario('2026-03-02', '2026-03-05', $otro);
    expect(array_column($dias, 'tipo'))->toBe(['descanso', 'laboral', 'descanso', 'laboral']);
});

it('aplica festivos y excepciones con la prioridad correcta', function () {
    asignar(['turno_id' => crearTurno('Oficina', '08:00', '17:00'), 'fecha_inicio' => '2026-03-02']);

    $this->postJson("{$this->base}/festivos/oficiales", ['anio' => 2026])->assertOk()->assertJsonPath('agregados', 7);
    $this->postJson("{$this->base}/festivos/oficiales", ['anio' => 2026])->assertJsonPath('agregados', 0);

    // 16 de marzo de 2026: tercer lunes de marzo.
    expect(calendario('2026-03-16', '2026-03-16')['2026-03-16']['tipo'])->toBe('festivo');

    $this->postJson("{$this->base}/excepciones", ['fecha' => '2026-03-16', 'tipo' => 'laboral', 'empleado_id' => $this->empleado, 'motivo' => 'Inventario'])
        ->assertCreated();
    $this->postJson("{$this->base}/excepciones", ['fecha' => '2026-03-17', 'tipo' => 'descanso', 'motivo' => 'Puente'])->assertCreated();
    $this->postJson("{$this->base}/excepciones", ['fecha' => '2026-03-17', 'tipo' => 'laboral', 'empleado_id' => $this->empleado, 'motivo' => 'Guardia'])
        ->assertCreated();
    $this->postJson("{$this->base}/excepciones", ['fecha' => '2026-03-18', 'tipo' => 'descanso', 'motivo' => 'Puente'])->assertCreated();

    $dias = calendario('2026-03-16', '2026-03-18');
    expect($dias['2026-03-16']['tipo'])->toBe('laboral')
        ->and($dias['2026-03-16']['origen'])->toBe('excepcion_empleado')
        ->and($dias['2026-03-17']['tipo'])->toBe('laboral')
        ->and($dias['2026-03-18']['tipo'])->toBe('descanso')
        ->and($dias['2026-03-18']['origen'])->toBe('excepcion_empresa');
});

it('conserva el historial al cambiar de turno', function () {
    asignar(['turno_id' => crearTurno('Mañana', '06:00', '14:00'), 'fecha_inicio' => '2026-03-02']);
    asignar(['turno_id' => crearTurno('Tarde', '14:00', '22:00'), 'fecha_inicio' => '2026-03-09'])->assertCreated();

    $dias = calendario('2026-03-06', '2026-03-09');
    expect($dias['2026-03-06']['turno']['nombre'])->toBe('Mañana')
        ->and($dias['2026-03-09']['turno']['nombre'])->toBe('Tarde');

    $this->getJson("{$this->base}/empleados/{$this->empleado}/turnos")
        ->assertJsonPath('data.1.fecha_fin', '2026-03-08');

    asignar(['turno_id' => crearTurno('Noche', '22:00', '06:00'), 'fecha_inicio' => '2026-03-05'])
        ->assertStatus(422)->assertJsonPath('codigo', 'FECHA_INVALIDA');
});

it('asigna masivamente por departamento sin incluir bajas', function () {
    $segundo = nuevoEmpleado('2');
    $tercero = nuevoEmpleado('3');
    $this->postJson("{$this->base}/empleados/{$tercero}/baja", ['fecha' => '2026-03-01', 'motivo' => 'Renuncia']);

    $this->postJson("{$this->base}/asignaciones-turno", [
        'turno_id' => crearTurno('Oficina', '08:00', '17:00'), 'departamento_id' => $this->departamento->id, 'fecha_inicio' => '2026-03-02',
    ])->assertOk()->assertJsonPath('asignados', 2);

    expect(calendario('2026-03-02', '2026-03-02', $segundo)['2026-03-02']['tipo'])->toBe('laboral');
});

it('valida turnos y rotaciones, e impide eliminar lo que está en uso', function () {
    $this->postJson("{$this->base}/turnos", [
        'nombre' => 'Vacío',
        'dias' => array_map(fn ($d) => ['dia_semana' => $d, 'es_laboral' => false], range(1, 7)),
    ])->assertStatus(422)->assertJsonValidationErrors(['dias'], 'errores');

    $turno = crearTurno('Oficina', '08:00', '17:00');

    $this->postJson("{$this->base}/rotaciones", ['nombre' => 'Sólo descanso', 'unidad' => 'dia', 'pasos' => [null, null]])
        ->assertStatus(422)->assertJsonValidationErrors(['pasos'], 'errores');

    asignar(['turno_id' => $turno, 'fecha_inicio' => '2026-03-02']);
    $this->deleteJson("{$this->base}/turnos/{$turno}")->assertStatus(422)->assertJsonPath('codigo', 'TURNO_EN_USO');

    $libre = crearTurno('Libre', '09:00', '18:00');
    $this->deleteJson("{$this->base}/turnos/{$libre}")->assertNoContent();
});

it('incluye el 1 de octubre en años de cambio de gobierno', function () {
    $this->postJson("{$this->base}/festivos/oficiales", ['anio' => 2030])->assertJsonPath('agregados', 8);

    $fechas = collect($this->getJson("{$this->base}/festivos?anio=2030")->json('data'))->pluck('fecha');

    expect($fechas)->toContain('2030-10-01', '2030-02-04', '2030-03-18', '2030-11-18');
});
