<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-07 18:00:00'); // sábado 7 de marzo, 12:00 en Ciudad de México

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50, 'limite_empresa' => 5]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['nombre' => 'Norte', 'zona_horaria' => 'America/Mexico_City']);
    $this->ventas = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Ventas']);
    $this->planta = Departamento::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";
    Sanctum::actingAs($this->admin);

    $turno = $this->postJson("{$this->base}/turnos", [
        'nombre' => 'Oficina', 'tolerancia_entrada_minuto' => 10,
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d, 'es_laboral' => $d <= 5,
            'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null,
        ], range(1, 7)),
    ])->json('data.id');

    $alta = function (string $numero, string $nombre, Departamento $departamento) use ($turno) {
        $id = $this->postJson("{$this->base}/empleados", [
            'numero_empleado' => $numero, 'nombre' => $nombre, 'apellido_paterno' => 'Prueba', 'fecha_alta' => '2026-01-01',
            'departamento_id' => $departamento->id,
        ])->json('data.id');
        $this->postJson("{$this->base}/empleados/{$id}/turnos", ['turno_id' => $turno, 'fecha_inicio' => '2026-03-02']);

        return Empleado::find($id);
    };
    $this->ana = $alta('1', 'Ana', $this->ventas);
    $this->beto = $alta('2', 'Beto', $this->planta);

    // Ana: lunes con retardo, martes completo, miércoles sin salida. Beto no checa en toda la semana.
    foreach ([['entrada', '2026-03-02 08:25'], ['salida', '2026-03-02 17:00'], ['entrada', '2026-03-03 07:58'], ['salida', '2026-03-03 18:30'], ['entrada', '2026-03-04 08:00']] as [$tipo, $hora]) {
        $this->postJson("{$this->base}/eventos-asistencia", ['empleado_id' => $this->ana->id, 'tipo' => $tipo, 'fecha_hora' => $hora, 'motivo' => 'Prueba'])->assertCreated();
    }
    $this->postJson("{$this->base}/calculos", ['desde' => '2026-03-02', 'hasta' => '2026-03-06', 'motivo' => 'Prueba'])->assertCreated();
});

function reporte(string $clave, array $filtros = []): array
{
    $consulta = http_build_query(['desde' => '2026-03-02', 'hasta' => '2026-03-06', ...$filtros]);

    return test()->getJson(test()->base."/reportes/{$clave}?{$consulta}")->assertOk()->json();
}

it('ofrece los 11 reportes; auditoría sólo con su permiso', function () {
    $this->getJson("{$this->base}/reportes")->assertOk()->assertJsonCount(11, 'data');

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);

    $this->getJson("{$this->base}/reportes")->assertJsonCount(10, 'data'); // con vacaciones.ver, sin auditoría
    $this->getJson("{$this->base}/reportes/auditoria")->assertForbidden();
});

it('arma la asistencia diaria y el concentrado por empleado', function () {
    $diaria = reporte('asistencia-diaria', ['empleado_id' => $this->ana->id]);

    expect(array_column($diaria['columnas'], 'clave'))->toContain('fecha', 'empleado', 'entrada', 'estatus')
        ->and($diaria['filas'])->toHaveCount(5)
        ->and($diaria['filas'][0])->toMatchArray(['fecha' => '02/03/2026', 'entrada' => '08:25', 'salida' => '17:00', 'retardo' => 25, 'estatus' => 'Completa'])
        ->and($diaria['filas'][1]['extra'])->toBe('1:32')
        ->and($diaria['filas'][2]['estatus'])->toBe('Incompleta');

    $concentrado = collect(reporte('concentrado')['filas'])->keyBy('numero_empleado');

    expect($concentrado['1'])->toMatchArray(['dias_laborales' => 5, 'asistencias' => 3, 'faltas' => 2, 'retardos' => 1, 'minutos_retardo' => 25])
        ->and($concentrado['2'])->toMatchArray(['faltas' => 5, 'asistencias' => 0]);
});

it('genera retardos, faltas, incompletas, incidencias y checadas', function () {
    expect(reporte('retardos')['filas'])->toHaveCount(1)
        ->and(reporte('retardos')['filas'][0])->toMatchArray(['empleado' => 'Ana Prueba', 'frecuencia' => 1, 'minutos' => 25])
        ->and(reporte('faltas')['filas'])->toHaveCount(7)
        ->and(reporte('incompletas')['filas'][0]['problema'])->toStartWith('Falta la salida')
        ->and(reporte('incidencias', ['incidencia_tipo' => 'falta'])['filas'])->toHaveCount(7)
        ->and(reporte('incidencias', ['incidencia_tipo' => 'retardo'])['filas'][0]['minutos'])->toBe(25)
        ->and(reporte('checadas')['filas'])->toHaveCount(5)
        ->and(reporte('checadas')['filas'][0])->toMatchArray(['fecha_hora' => '02/03/2026 08:25', 'metodo' => 'Manual', 'estatus' => 'Aceptada'])
        ->and(reporte('tiempo-extra')['filas'][0])->toMatchArray(['fecha' => '03/03/2026', 'calculado' => '1:32', 'estatus' => 'Sin solicitar'])
        // Los cambios de la preparación se registraron hoy (7 de marzo).
        ->and(reporte('auditoria', ['hasta' => '2026-03-07'])['filas'])->not->toBeEmpty();
});

it('respeta el ámbito y los filtros de organización', function () {
    expect(collect(reporte('faltas', ['departamento_id' => $this->planta->id])['filas'])->pluck('empleado')->unique()->all())->toBe(['Beto Prueba']);

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    $supervisor->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'departamento', 'referencia_id' => $this->ventas->id]);
    Sanctum::actingAs($supervisor);

    expect(collect(reporte('concentrado')['filas'])->pluck('numero_empleado')->all())->toBe(['1']);
    $this->getJson("{$this->base}/tablero")->assertOk()->assertJsonPath('data.hoy.empleados_activos', 1);
});

it('exporta a Excel y PDF', function () {
    $excel = $this->get("{$this->base}/reportes/asistencia-diaria/excel?desde=2026-03-02&hasta=2026-03-06");
    $excel->assertOk();
    expect($excel->headers->get('content-type'))->toContain('spreadsheetml')
        ->and($excel->headers->get('content-disposition'))->toContain('asistencia-diaria_2026-03-02_2026-03-06.xlsx');

    $pdf = $this->get("{$this->base}/reportes/concentrado/pdf?desde=2026-03-02&hasta=2026-03-06");
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
});

it('consolida reportes y tablero de todas las empresas de la cuenta', function () {
    $sur = Empresa::factory()->for($this->cuenta)->create(['nombre' => 'Sur', 'zona_horaria' => 'America/Mexico_City']);
    Sanctum::actingAs($this->admin->fresh()); // el usuario en memoria aún no conoce la empresa nueva
    $this->postJson("/api/v1/empresas/{$sur->id}/empleados", [
        'numero_empleado' => '1', 'nombre' => 'Carla', 'apellido_paterno' => 'Sur', 'fecha_alta' => '2026-01-01',
    ])->assertCreated();

    $consolidado = $this->getJson('/api/v1/cuenta/reportes/checadas?desde=2026-03-02&hasta=2026-03-06')->assertOk()->json();
    expect($consolidado['columnas'][0]['clave'])->toBe('empresa')
        ->and($consolidado['filas'][0]['empresa'])->toBe('Norte');

    $this->getJson('/api/v1/cuenta/tablero')
        ->assertOk()
        ->assertJsonCount(2, 'data.empresas')
        ->assertJsonPath('data.total.hoy.empleados_activos', 3)
        ->assertJsonPath('data.empresas.0.ayer.faltas', 2); // viernes 6: faltaron Ana y Beto
});

it('el tablero de la empresa resume hoy, ayer, pendientes y tendencia', function () {
    $this->travelTo('2026-03-05 15:00:00'); // jueves 09:00
    $this->postJson("{$this->base}/eventos-asistencia", ['empleado_id' => $this->beto->id, 'tipo' => 'entrada', 'fecha_hora' => '2026-03-05 08:30', 'motivo' => 'Prueba']);

    $tablero = $this->getJson("{$this->base}/tablero")->assertOk()->json('data');

    // La entrada sin salida de Ana fue hace más de 18 h: ya no cuenta como presente.
    expect($tablero['hoy'])->toMatchArray(['empleados_activos' => 2, 'checaron' => 1, 'presentes' => 1, 'retardos' => 1])
        ->and($tablero['ayer'])->toMatchArray(['fecha' => '2026-03-04', 'incompletas' => 1, 'faltas' => 1])
        ->and($tablero['pendientes']['incidencias_abiertas'])->toBeGreaterThan(0)
        ->and($tablero['tendencia'])->not->toBeEmpty()
        // Empatan en frecuencia; primero quien acumula más minutos (Beto, 30 hoy; Ana, 25 el lunes).
        ->and(collect($tablero['retardos_frecuentes'])->pluck('empleado.nombre')->all())->toBe(['Beto Prueba', 'Ana Prueba']);
});
