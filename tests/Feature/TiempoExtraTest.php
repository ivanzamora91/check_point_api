<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Servicios\ServicioCredenciales;
use Database\Seeders\PermisosSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-09 18:00:00'); // lunes 9 de marzo, 12:00 en Ciudad de México

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['zona_horaria' => 'America/Mexico_City']);
    $this->departamento = Departamento::factory()->for($this->empresa)->create();
    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";
    Sanctum::actingAs($this->admin);

    $id = $this->postJson("{$this->base}/empleados", [
        'numero_empleado' => '8', 'nombre' => 'Rosa', 'apellido_paterno' => 'Paz', 'fecha_alta' => '2026-01-01',
        'departamento_id' => $this->departamento->id,
    ])->json('data.id');
    $this->empleado = Empleado::find($id);

    $turno = $this->postJson("{$this->base}/turnos", [
        'nombre' => 'Oficina', 'minimo_extra_minuto' => 30,
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d, 'es_laboral' => $d <= 5,
            'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null,
        ], range(1, 7)),
    ])->json('data.id');
    $this->postJson("{$this->base}/empleados/{$id}/turnos", ['turno_id' => $turno, 'fecha_inicio' => '2026-03-02']);

    // Lunes 2: dos horas después de la salida.
    checadaRh('entrada', '2026-03-02 08:00');
    $this->salida = checadaRh('salida', '2026-03-02 19:00');

    app(ServicioCredenciales::class)->generarParaEmpleado($this->empleado, false, $this->admin);
    $this->usuarioEmpleado = $this->empleado->refresh()->usuario;

    $this->autorizador = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($this->autorizador, 'autorizador_tiempo_extra', $this->empresa);
});

function checadaRh(string $tipo, string $fechaHora, ?int $reemplaza = null): int
{
    return test()->postJson(test()->base.'/eventos-asistencia', [
        'empleado_id' => test()->empleado->id, 'tipo' => $tipo, 'fecha_hora' => $fechaHora,
        'motivo' => 'Prueba', 'reemplaza_id' => $reemplaza,
    ])->assertCreated()->json('data.id');
}

function lunesVigente(): Jornada
{
    return Jornada::where('empleado_id', test()->empleado->id)->whereDate('fecha', '2026-03-02')->where('es_vigente', true)->sole();
}

it('el empleado solicita su extra sin pasar de lo calculado y sin duplicar', function () {
    Sanctum::actingAs($this->usuarioEmpleado);

    $dia = $this->getJson('/api/v1/mi/tiempo-extra')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($dia['minuto_extra_calculado'])->toBe(120)->and($dia['solicitud'])->toBeNull();

    $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => $dia['jornada_id'], 'minuto_solicitado' => 150, 'motivo' => 'Cierre de mes'])
        ->assertStatus(422)->assertJsonPath('codigo', 'MINUTOS_EXCEDIDOS');
    $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => $dia['jornada_id'], 'minuto_solicitado' => 90, 'motivo' => 'Cierre de mes'])
        ->assertCreated()->assertJsonPath('data.estatus', 'pendiente');
    $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => $dia['jornada_id'], 'minuto_solicitado' => 30, 'motivo' => 'Otra'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SOLICITUD_EXISTENTE');

    $this->getJson('/api/v1/mi/tiempo-extra')->assertJsonPath('data.0.solicitud.minuto_solicitado', 90);
});

it('otra persona autoriza total, parcial o rechaza, y queda en la jornada', function () {
    Sanctum::actingAs($this->usuarioEmpleado);
    $id = $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => lunesVigente()->id, 'minuto_solicitado' => 90, 'motivo' => 'Inventario'])->json('data.id');

    Sanctum::actingAs($this->autorizador);
    $this->getJson("{$this->base}/tiempo-extra")->assertOk()->assertJsonPath('meta.pendientes', 1)->assertJsonPath('data.0.jornada.minuto_neto', 660);

    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'parcial', 'minuto_aprobado' => 60])
        ->assertStatus(422)->assertJsonValidationErrors(['comentario'], 'errores');
    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'parcial', 'minuto_aprobado' => 90, 'comentario' => 'x'])
        ->assertStatus(422)->assertJsonPath('codigo', 'MINUTOS_INVALIDOS');
    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'parcial', 'minuto_aprobado' => 60, 'comentario' => 'Sólo una hora era necesaria'])
        ->assertOk()->assertJsonPath('data.estatus', 'parcial')->assertJsonPath('data.revisado_por', $this->autorizador->nombre);

    expect(lunesVigente()->minuto_extra_autorizado)->toBe(60);

    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'aprobar'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SOLICITUD_NO_PENDIENTE');
});

it('quien solicita no puede autorizar su propia solicitud', function () {
    $jefe = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($jefe, 'supervisor', $this->empresa);
    asignarRol($jefe, 'autorizador_tiempo_extra', $this->empresa);
    Sanctum::actingAs($jefe);

    $this->getJson("{$this->base}/tiempo-extra/candidatas")->assertOk()->assertJsonCount(1, 'data');

    $id = $this->postJson("{$this->base}/tiempo-extra", ['jornada_id' => lunesVigente()->id, 'minuto_solicitado' => 120, 'motivo' => 'Entrega urgente'])
        ->assertCreated()->assertJsonPath('data.solicitado_por', $jefe->nombre)->json('data.id');

    $this->getJson("{$this->base}/tiempo-extra/candidatas")->assertJsonCount(0, 'data');
    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'aprobar'])
        ->assertForbidden()->assertJsonPath('codigo', 'AUTORIZACION_PROPIA');

    // Un supervisor sin permiso de autorizar ni siquiera llega a la revisión.
    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);
    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'aprobar'])->assertForbidden();
});

it('al recalcular conserva lo autorizado sin pasar del nuevo extra', function () {
    Sanctum::actingAs($this->usuarioEmpleado);
    $id = $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => lunesVigente()->id, 'minuto_solicitado' => 120, 'motivo' => 'Inventario'])->json('data.id');
    Sanctum::actingAs($this->autorizador);
    $this->postJson("{$this->base}/tiempo-extra/{$id}/revision", ['decision' => 'aprobar'])->assertOk();
    expect(lunesVigente()->minuto_extra_autorizado)->toBe(120);

    // Corrección: en realidad salió a las 18:30 → 90 min de extra; lo autorizado se ajusta a 90.
    Sanctum::actingAs($this->admin);
    $nueva = checadaRh('salida', '2026-03-02 18:30', reemplaza: $this->salida);
    expect(lunesVigente()->minuto_extra_calculado)->toBe(90)
        ->and(lunesVigente()->minuto_extra_autorizado)->toBe(90);

    // Y si ya no hay extra, no queda nada autorizado.
    checadaRh('salida', '2026-03-02 17:10', reemplaza: $nueva);
    expect(lunesVigente()->minuto_extra_autorizado)->toBe(0);
});

it('el extra se solicita dentro de 30 días y el solicitante puede retirarlo', function () {
    Sanctum::actingAs($this->usuarioEmpleado);
    $id = $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => lunesVigente()->id, 'minuto_solicitado' => 60, 'motivo' => 'Inventario'])->json('data.id');

    $this->postJson("/api/v1/mi/tiempo-extra/{$id}/cancelacion")->assertOk()->assertJsonPath('data.estatus', 'cancelada');

    $this->travelTo('2026-04-15 18:00:00');
    $this->postJson('/api/v1/mi/tiempo-extra', ['jornada_id' => lunesVigente()->id, 'minuto_solicitado' => 60, 'motivo' => 'Tarde'])
        ->assertStatus(422)->assertJsonPath('codigo', 'FUERA_DE_PLAZO');
});
