<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Incidencia;
use App\Models\Jornada;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Servicios\ServicioCredenciales;
use App\Servicios\ServicioPoliticas;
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
        'numero_empleado' => '5', 'nombre' => 'Luis', 'apellido_paterno' => 'Mora', 'fecha_alta' => '2026-01-01',
        'departamento_id' => $this->departamento->id,
    ])->json('data.id');
    $this->empleado = Empleado::find($id);

    $this->oficina = turnoPara('Oficina', '08:00', '17:00');
    $this->postJson("{$this->base}/empleados/{$id}/turnos", ['turno_id' => $this->oficina, 'fecha_inicio' => '2026-03-02'])->assertCreated();
});

function turnoPara(string $nombre, string $entrada, string $salida): int
{
    return test()->postJson(test()->base.'/turnos', [
        'nombre' => $nombre,
        'tolerancia_entrada_minuto' => 10,
        'minimo_extra_minuto' => 30,
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d, 'es_laboral' => $d <= 5,
            'hora_entrada' => $d <= 5 ? $entrada : null, 'hora_salida' => $d <= 5 ? $salida : null,
        ], range(1, 7)),
    ])->assertCreated()->json('data.id');
}

/** Checada capturada por RH (hora local); dispara el recálculo de ese día. */
function marcar(string $tipo, string $fechaHora): void
{
    test()->postJson(test()->base.'/eventos-asistencia', [
        'empleado_id' => test()->empleado->id, 'tipo' => $tipo, 'fecha_hora' => $fechaHora, 'motivo' => 'Prueba',
    ])->assertCreated();
}

function jornadaDe(string $fecha): Jornada
{
    return Jornada::where('empleado_id', test()->empleado->id)->whereDate('fecha', $fecha)->where('es_vigente', true)->sole();
}

function calcularRango(string $desde, string $hasta): void
{
    test()->postJson(test()->base.'/calculos', ['desde' => $desde, 'hasta' => $hasta, 'motivo' => 'Prueba'])->assertCreated();
}

it('calcula un día completo con retardo en cuanto se registran las checadas', function () {
    marcar('entrada', '2026-03-02 08:20');
    marcar('salida', '2026-03-02 17:05');

    $jornada = jornadaDe('2026-03-02');

    expect($jornada->estatus)->toBe('completa')
        ->and($jornada->minuto_programado)->toBe(540)
        ->and($jornada->minuto_neto)->toBe(525)
        ->and($jornada->minuto_retardo)->toBe(20)
        ->and($jornada->minuto_extra_calculado)->toBe(0)
        ->and($jornada->intervalos)->toHaveCount(1)
        ->and(Incidencia::where('tipo', 'retardo')->sole()->minuto)->toBe(20)
        // Sigue abierta aunque el día se recalculó con la salida (sólo se descarta lo que ya no aplica).
        ->and(Incidencia::where('tipo', 'retardo')->sole()->estatus)->toBe('abierta')
        ->and(Incidencia::where('tipo', 'checada_faltante')->sole()->estatus)->toBe('descartada');
});

it('marca falta sólo en días laborales sin checadas, sin permiso y ya terminados', function () {
    calcularRango('2026-03-02', '2026-03-09');

    expect(jornadaDe('2026-03-03')->estatus)->toBe('ausencia')
        ->and(jornadaDe('2026-03-07')->estatus)->toBe('descanso')
        // Hoy a mediodía la jornada sigue en curso: aún no es falta.
        ->and(jornadaDe('2026-03-09')->estatus)->toBe('en_curso')
        ->and(Incidencia::where('tipo', 'falta')->count())->toBe(5);

    // Un permiso autorizado convierte la falta en permiso y descarta la incidencia.
    $tipo = collect($this->getJson("{$this->base}/tipos-permisos")->json('data'))->firstWhere('clave', 'VAC')['id'];
    $this->postJson("{$this->base}/permisos-laborales", [
        'empleado_id' => $this->empleado->id, 'tipo_permiso_id' => $tipo, 'fecha_inicio' => '2026-03-03', 'fecha_fin' => '2026-03-04',
    ])->assertCreated()->assertJsonPath('data.estatus', 'autorizado')->assertJsonPath('data.dias', 2);

    expect(jornadaDe('2026-03-03')->estatus)->toBe('permiso')
        ->and(jornadaDe('2026-03-03')->detalle)->toBe('Vacaciones')
        ->and(Incidencia::where('tipo', 'falta')->where('estatus', 'abierta')->count())->toBe(3);
});

it('asigna el turno nocturno al día en que empieza', function () {
    $noche = turnoPara('Noche', '22:00', '06:00');
    $this->postJson("{$this->base}/empleados/{$this->empleado->id}/turnos", ['turno_id' => $noche, 'fecha_inicio' => '2026-03-02']);

    marcar('entrada', '2026-03-02 21:55');
    marcar('salida', '2026-03-03 06:10');

    $lunes = jornadaDe('2026-03-02');

    expect($lunes->estatus)->toBe('completa')
        ->and($lunes->minuto_neto)->toBe(495)
        ->and($lunes->minuto_retardo)->toBe(0)
        ->and(Jornada::where('empleado_id', $this->empleado->id)->whereDate('fecha', '2026-03-03')->where('es_vigente', true)->value('estatus'))
        ->not->toBe('completa');
});

it('descuenta la comida registrada y avisa si se excede', function () {
    // Las políticas no rigen hacia atrás: se define antes de los días calculados.
    $this->travelTo('2026-03-01 18:00:00');
    app(ServicioPoliticas::class)->crearExcepcion($this->empresa, 'empleado', $this->empleado->id, [
        'modalidad_comida' => 'por_checada', 'duracion_comida_minuto' => 60, 'tolerancia_comida_minuto' => 10,
    ], $this->admin);
    $this->travelTo('2026-03-09 18:00:00');

    marcar('entrada', '2026-03-02 08:00');
    marcar('salida_comida', '2026-03-02 13:00');
    marcar('regreso_comida', '2026-03-02 14:30');
    marcar('salida', '2026-03-02 18:00');

    $jornada = jornadaDe('2026-03-02');

    expect($jornada->minuto_programado)->toBe(480)
        ->and($jornada->minuto_trabajado)->toBe(600)
        ->and($jornada->minuto_pausa)->toBe(90)
        ->and($jornada->minuto_neto)->toBe(510)
        ->and($jornada->minuto_extra_calculado)->toBe(30)
        ->and(Incidencia::where('tipo', 'comida_excedida')->sole()->minuto)->toBe(30);
});

it('guarda el historial al recalcular y respeta lo que decidió una persona', function () {
    marcar('entrada', '2026-03-02 08:30');

    expect(jornadaDe('2026-03-02')->estatus)->toBe('incompleta');
    $faltante = Incidencia::where('tipo', 'checada_faltante')->sole();
    $retardo = Incidencia::where('tipo', 'retardo')->sole();

    $this->postJson("{$this->base}/incidencias/{$retardo->id}/resolucion", ['estatus' => 'justificada'])
        ->assertStatus(422)->assertJsonValidationErrors(['comentario'], 'errores');
    $this->postJson("{$this->base}/incidencias/{$retardo->id}/resolucion", ['estatus' => 'justificada', 'comentario' => 'Cita médica'])
        ->assertOk()->assertJsonPath('data.resuelto_por', $this->admin->nombre);

    marcar('salida', '2026-03-02 17:00');

    $jornada = jornadaDe('2026-03-02');
    expect($jornada->estatus)->toBe('completa')
        ->and($faltante->refresh()->estatus)->toBe('descartada')
        ->and($retardo->refresh()->estatus)->toBe('justificada');

    $this->getJson("{$this->base}/jornadas/{$jornada->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data.versiones')
        ->assertJsonPath('data.versiones.1.estatus', 'incompleta');

    // Recalcular sin cambios no crea otra versión.
    calcularRango('2026-03-02', '2026-03-02');
    expect(Jornada::where('empleado_id', $this->empleado->id)->whereDate('fecha', '2026-03-02')->count())->toBe(2);
});

it('cuenta como extra el trabajo en un día de descanso', function () {
    marcar('entrada', '2026-03-07 09:00');
    marcar('salida', '2026-03-07 13:00');

    $sabado = jornadaDe('2026-03-07');

    expect($sabado->estatus)->toBe('descanso')
        ->and($sabado->minuto_extra_calculado)->toBe(240)
        ->and(Incidencia::where('tipo', 'trabajo_en_descanso')->sole()->descripcion)->toBe('Trabajó 4:00 h en su día de descanso.');
});

it('lista jornadas con resumen e incidencias abiertas por ámbito', function () {
    calcularRango('2026-03-02', '2026-03-06');

    $this->getJson("{$this->base}/jornadas?desde=2026-03-02&hasta=2026-03-06")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.resumen.ausencia', 5)
        ->assertJsonPath('data.0.empleado.numero_empleado', '5');

    $this->getJson("{$this->base}/incidencias?desde=2026-03-01&hasta=2026-03-09")
        ->assertOk()->assertJsonPath('meta.abiertas', 5);

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    $otro = Departamento::factory()->for($this->empresa)->create();
    $supervisor->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'departamento', 'referencia_id' => $otro->id]);
    Sanctum::actingAs($supervisor);

    $this->getJson("{$this->base}/jornadas?desde=2026-03-02&hasta=2026-03-06")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("{$this->base}/calculos", ['desde' => '2026-03-02', 'hasta' => '2026-03-02', 'motivo' => 'x'])->assertForbidden();
});

it('el empleado solicita permisos y recursos humanos los autoriza', function () {
    app(ServicioCredenciales::class)->generarParaEmpleado($this->empleado, false, $this->admin);
    Sanctum::actingAs($this->empleado->refresh()->usuario);

    $tipos = $this->getJson('/api/v1/mi/permisos')->assertOk()->json('tipos');
    $vacaciones = collect($tipos)->firstWhere('nombre', 'Vacaciones')['id'];

    $id = $this->postJson('/api/v1/mi/permisos', [
        'tipo_permiso_id' => $vacaciones, 'fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-20', 'motivo' => 'Viaje',
    ])->assertCreated()->assertJsonPath('data.estatus', 'pendiente')->json('data.id');

    $this->postJson('/api/v1/mi/permisos', [
        'tipo_permiso_id' => $vacaciones, 'fecha_inicio' => '2026-03-18', 'fecha_fin' => '2026-03-19',
    ])->assertStatus(422)->assertJsonPath('codigo', 'PERMISO_TRASLAPADO');

    Sanctum::actingAs($this->admin);
    $this->getJson("{$this->base}/permisos-laborales")->assertJsonPath('meta.pendientes', 1);
    $this->postJson("{$this->base}/permisos-laborales/{$id}/decision", ['decision' => 'autorizar'])
        ->assertOk()->assertJsonPath('data.estatus', 'autorizado');
    $this->postJson("{$this->base}/permisos-laborales/{$id}/cancelacion", ['comentario' => 'Cambió de fechas'])
        ->assertOk()->assertJsonPath('data.estatus', 'cancelado');
});

it('el empleado retira su solicitud pendiente, pero no la autorizada ni la de otro', function () {
    app(ServicioCredenciales::class)->generarParaEmpleado($this->empleado, false, $this->admin);
    $usuario = $this->empleado->refresh()->usuario;
    Sanctum::actingAs($usuario);
    $vacaciones = collect($this->getJson('/api/v1/mi/permisos')->json('tipos'))->firstWhere('nombre', 'Vacaciones')['id'];
    $solicitar = fn (string $desde, string $hasta) => $this->postJson('/api/v1/mi/permisos', [
        'tipo_permiso_id' => $vacaciones, 'fecha_inicio' => $desde, 'fecha_fin' => $hasta,
    ])->assertCreated()->json('data.id');

    $pendiente = $solicitar('2026-03-16', '2026-03-17');
    $this->postJson("/api/v1/mi/permisos/{$pendiente}/cancelacion")
        ->assertOk()->assertJsonPath('data.estatus', 'cancelado');
    // Ya retirada, las mismas fechas se pueden volver a pedir.
    $autorizado = $solicitar('2026-03-16', '2026-03-17');

    Sanctum::actingAs($this->admin);
    $this->postJson("{$this->base}/permisos-laborales/{$autorizado}/decision", ['decision' => 'autorizar'])->assertOk();

    Sanctum::actingAs($usuario);
    $this->postJson("/api/v1/mi/permisos/{$autorizado}/cancelacion")->assertStatus(422)->assertJsonPath('codigo', 'PERMISO_NO_PENDIENTE');

    $otro = Empleado::factory()->for($this->empresa)->create();
    $ajeno = $otro->permisosLaborales()->create([
        'empresa_id' => $this->empresa->id, 'tipo_permiso_id' => $vacaciones, 'fecha_inicio' => '2026-03-23',
        'fecha_fin' => '2026-03-23', 'estatus' => 'pendiente', 'solicitado_por' => $this->admin->id,
    ]);
    $this->postJson("/api/v1/mi/permisos/{$ajeno->id}/cancelacion")->assertNotFound();
});

it('el cálculo nocturno cierra el día anterior', function () {
    $this->artisan('asistencia:calcular')->assertSuccessful();

    expect(jornadaDe('2026-03-08')->estatus)->toBe('descanso');

    $this->artisan('asistencia:calcular', ['--fecha' => '2026-03-06'])->assertSuccessful();
    expect(jornadaDe('2026-03-06')->estatus)->toBe('ausencia');
});
