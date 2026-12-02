<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\OrdenMicrosip;
use App\Models\PermisoLaboral;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Turno;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use App\Notifications\NotificacionVacaciones;
use App\Servicios\ServicioCredenciales;
use App\Servicios\ServicioVacaciones;
use Database\Seeders\PermisosSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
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

    $turno = $this->postJson("{$this->base}/turnos", [
        'nombre' => 'Oficina',
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d, 'es_laboral' => $d <= 5,
            'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null,
        ], range(1, 7)),
    ])->json('data.id');

    $alta = function (string $numero, string $nombre, string $alta, ?int $jefe = null) use ($turno) {
        $id = $this->postJson("{$this->base}/empleados", [
            'numero_empleado' => $numero, 'nombre' => $nombre, 'apellido_paterno' => 'Paz', 'fecha_alta' => $alta,
            'departamento_id' => $this->departamento->id, 'jefe_empleado_id' => $jefe,
        ])->assertCreated()->json('data.id');
        $this->postJson("{$this->base}/empleados/{$id}/turnos", ['turno_id' => $turno, 'fecha_inicio' => '2026-01-01'])->assertSuccessful();
        $empleado = Empleado::find($id);
        app(ServicioCredenciales::class)->generarParaEmpleado($empleado, false, $this->admin);

        return $empleado->refresh();
    };

    $this->jefe = $alta('1', 'Jefa', '2015-01-10');
    $this->rosa = $alta('8', 'Rosa', '2023-02-01', $this->jefe->id); // cumplió 3 años el 1 de febrero
    $this->luis = $alta('9', 'Luis', '2024-01-15'); // sin jefe directo

    $this->rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($this->rh, 'recursos_humanos', $this->empresa);

    // Política: LFT, jefe → RH, corte el 1 de enero (los aniversarios anteriores vienen de la carga inicial).
    $this->putJson("{$this->base}/vacaciones/politica", [
        'activo' => true,
        'tabla_dias' => [['desde' => 1, 'hasta' => 1, 'dias' => 12], ['desde' => 2, 'hasta' => 2, 'dias' => 14], ['desde' => 3, 'hasta' => 5, 'dias' => 16]],
        'pasos' => ['jefe_directo', 'recursos_humanos'],
        'fecha_corte' => '2026-01-01',
    ])->assertOk()->assertJsonPath('data.activo', true);
});

function comoEmpleado(Empleado $empleado): void
{
    Sanctum::actingAs($empleado->usuario);
}

it('crea los aniversarios desde el corte, toma la carga inicial y calcula el disponible', function () {
    comoEmpleado($this->rosa);
    $this->getJson('/api/v1/mi/vacaciones')
        ->assertOk()
        ->assertJsonPath('data.saldo.periodos.0.aniversario', 3)
        ->assertJsonPath('data.saldo.periodos.0.otorgado', 16)
        ->assertJsonPath('data.saldo.disponible', 16);

    // Carga inicial del aniversario 2 (anterior al corte): 14 otorgados, 10 ya tomados.
    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}/periodos", ['aniversario' => 2, 'dias_otorgados' => 14, 'dias_tomados' => 10])
        ->assertCreated()->assertJsonPath('data.disponible', 20);

    // Ajuste con motivo.
    $periodo = $this->rosa->periodosVacaciones()->where('aniversario', 3)->first();
    $this->postJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}/ajustes", ['periodo_id' => $periodo->id, 'dias' => -1, 'motivo' => 'Día a cuenta'])
        ->assertCreated()->assertJsonPath('data.disponible', 19);

    // Un aniversario que todavía no se cumple no se puede cargar.
    $this->postJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}/periodos", ['aniversario' => 4, 'dias_otorgados' => 16])
        ->assertStatus(422)->assertJsonPath('codigo', 'PERIODO_INVALIDO');

    // La tabla de días no puede tener huecos.
    $this->putJson("{$this->base}/vacaciones/politica", [
        'activo' => true, 'tabla_dias' => [['desde' => 1, 'hasta' => 1, 'dias' => 12], ['desde' => 3, 'hasta' => 5, 'dias' => 16]], 'pasos' => ['recursos_humanos'],
    ])->assertStatus(422)->assertJsonPath('codigo', 'TABLA_INVALIDA');
});

it('carga los saldos iniciales desde Excel, todo o nada', function () {
    Sanctum::actingAs($this->rh);
    $csv = fn (string $contenido) => UploadedFile::fake()->createWithContent('saldos.csv', $contenido);

    $this->post("{$this->base}/vacaciones/carga", ['archivo' => $csv("numero_empleado,aniversario,dias_otorgados,dias_tomados\n8,2,14,10\n99,1,12,0\n9,3,16,0")], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('validas', 1)
        ->assertJsonPath('errores.0.campo', 'numero_empleado')
        ->assertJsonPath('errores.1.campo', 'aniversario'); // Luis no cumple 3 años
    expect($this->rosa->periodosVacaciones()->where('aniversario', 2)->exists())->toBeFalse();

    $this->post("{$this->base}/vacaciones/carga", ['archivo' => $csv("numero_empleado,aniversario,dias_otorgados,dias_tomados\n8,2,14,10\n9,1,12,5")], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('cargados', 2);

    $this->getJson("{$this->base}/vacaciones/saldos")->assertOk()
        ->assertJsonPath('data.1.empleado.numero_empleado', '8')
        ->assertJsonPath('data.1.disponible', 20)
        ->assertJsonPath('data.2.disponible', 21); // aniversario 1 cargado (7 restantes) + el 2, creado por Kron (14)
});

it('el jefe directo aprueba y luego Recursos Humanos; se consume el aniversario más antiguo', function () {
    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}/periodos", ['aniversario' => 2, 'dias_otorgados' => 14, 'dias_tomados' => 10]);

    comoEmpleado($this->rosa);
    $this->getJson('/api/v1/mi/vacaciones/dias?fecha_inicio=2026-03-16&fecha_fin=2026-03-22')->assertJsonPath('data.dias', 5)->assertJsonPath('data.restante', 15);
    $id = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-22', 'motivo' => 'Viaje'])
        ->assertCreated()
        ->assertJsonPath('data.dias', 5)
        ->assertJsonPath('data.estatus', 'pendiente')
        ->assertJsonPath('data.paso_actual', 1)
        ->assertJsonPath('data.pasos.0.tipo', 'jefe_directo')
        ->assertJsonPath('data.pasos.0.aprobador', $this->jefe->usuario->nombre)
        ->json('data.id');
    $this->getJson('/api/v1/mi/vacaciones')->assertJsonPath('data.saldo.comprometido', 5)->assertJsonPath('data.saldo.disponible', 15);

    // RH todavía no puede aprobar el paso 2; el jefe ve la solicitud en su bandeja.
    comoEmpleado($this->jefe);
    $this->getJson('/api/v1/mi/equipo/vacaciones')->assertJsonCount(1, 'data.por_aprobar')->assertJsonCount(1, 'data.calendario');
    $this->postJson("/api/v1/mi/equipo/vacaciones/{$id}/aprobacion", ['comentario' => 'Adelante'])
        ->assertOk()->assertJsonPath('data.paso_actual', 2)->assertJsonPath('data.pasos.0.estatus', 'aprobado');
    $this->getJson('/api/v1/mi/equipo/vacaciones')->assertJsonCount(0, 'data.por_aprobar');

    Sanctum::actingAs($this->rh);
    $this->getJson("{$this->base}/vacaciones/solicitudes?por_resolver=1")->assertJsonCount(1, 'data')->assertJsonPath('data.0.puede_resolver', true);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertOk()->assertJsonPath('data.estatus', 'autorizado');

    // 4 días del aniversario 2 y 1 del 3.
    $usos = PermisoLaboral::find($id)->usosVacaciones()->with('periodo')->get()->mapWithKeys(fn ($u) => [$u->periodo->aniversario => $u->dia]);
    expect($usos->all())->toBe([2 => 4.0, 3 => 1.0]);
    $this->getJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}")->assertJsonPath('data.saldo.disponible', 15)->assertJsonPath('data.saldo.comprometido', 0);

    // Cancelar (RH) regresa los días.
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/cancelacion", ['comentario' => 'Cambio de planes'])->assertOk()->assertJsonPath('data.estatus', 'cancelado');
    $this->getJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}")->assertJsonPath('data.saldo.disponible', 20);
});

it('sin anticipo, con anticipación mínima y sin jefe pasa directo a Recursos Humanos', function () {
    comoEmpleado($this->rosa);
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-04-17'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SALDO_INSUFICIENTE');
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-14', 'fecha_fin' => '2026-03-15'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SIN_DIAS_HABILES'); // fin de semana
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-02', 'fecha_fin' => '2026-03-03'])
        ->assertStatus(422)->assertJsonPath('codigo', 'SIN_ANTICIPACION');

    // Luis no tiene jefe: el paso del jefe se omite. 2 años cumplidos el 15/01/2026 = 14 días.
    comoEmpleado($this->luis);
    $id = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])
        ->assertCreated()->assertJsonPath('data.paso_actual', 2)->assertJsonPath('data.pasos.0.estatus', 'omitido')->json('data.id');

    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertOk()->assertJsonPath('data.estatus', 'autorizado');
});

it('nadie aprueba lo suyo ni dos pasos; RH puede aprobar en lugar del jefe', function () {
    comoEmpleado($this->rosa);
    $id = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])->json('data.id');

    // Otro empleado no es su jefe.
    comoEmpleado($this->luis);
    $this->postJson("/api/v1/mi/equipo/vacaciones/{$id}/aprobacion")->assertNotFound();

    // RH aprueba en lugar del jefe, pero el paso de RH lo debe hacer otra persona.
    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertOk()->assertJsonPath('data.paso_actual', 2);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertForbidden()->assertJsonPath('codigo', 'APROBACION_DUPLICADA');

    // Ya aprobada por un paso, el empleado no la puede retirar.
    comoEmpleado($this->rosa);
    $this->postJson("/api/v1/mi/vacaciones/{$id}/retiro")->assertStatus(422)->assertJsonPath('codigo', 'PERMISO_EN_APROBACION');

    // Un RH limitado a otro departamento no la ve.
    $otro = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($otro, 'recursos_humanos', $this->empresa);
    UsuarioAmbito::create(['usuario_id' => $otro->id, 'empresa_id' => $this->empresa->id, 'tipo' => UsuarioAmbito::DEPARTAMENTO, 'referencia_id' => Departamento::factory()->for($this->empresa)->create()->id]);
    Sanctum::actingAs($otro);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertNotFound();

    // El administrador de la cuenta sí cierra el segundo paso.
    Sanctum::actingAs($this->admin);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion")->assertOk()->assertJsonPath('data.estatus', 'autorizado');
});

it('el jefe rechaza, el empleado retira lo pendiente y el flujo genérico ya no acepta vacaciones', function () {
    comoEmpleado($this->rosa);
    $uno = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])->json('data.id');
    $dos = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-23', 'fecha_fin' => '2026-03-24'])->json('data.id');
    $this->postJson("/api/v1/mi/vacaciones/{$dos}/retiro")->assertOk()->assertJsonPath('data.estatus', 'cancelado');

    comoEmpleado($this->jefe);
    $this->postJson("/api/v1/mi/equipo/vacaciones/{$uno}/rechazo", [])->assertStatus(422);
    $this->postJson("/api/v1/mi/equipo/vacaciones/{$uno}/rechazo", ['comentario' => 'Cierre de mes'])
        ->assertOk()->assertJsonPath('data.estatus', 'rechazado')->assertJsonPath('data.pasos.0.estatus', 'rechazado');

    comoEmpleado($this->rosa);
    $this->getJson('/api/v1/mi/vacaciones')->assertJsonPath('data.saldo.disponible', 16);
    // Mis permisos ya no ofrece vacaciones y no las acepta.
    $tipos = $this->getJson('/api/v1/mi/permisos')->collect('tipos');
    expect($tipos->pluck('nombre'))->not->toContain('Vacaciones');
    $vac = $this->empresa->tiposPermisos()->where('clave', 'VAC')->value('id');
    $this->postJson('/api/v1/mi/permisos', ['tipo_permiso_id' => $vac, 'fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])
        ->assertStatus(422)->assertJsonPath('codigo', 'USAR_MODULO_VACACIONES');

    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/permisos-laborales", ['empleado_id' => $this->rosa->id, 'tipo_permiso_id' => $vac, 'fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])
        ->assertStatus(422)->assertJsonPath('codigo', 'USAR_MODULO_VACACIONES');

    // RH puede registrarlas ya autorizadas (sin pasos) desde el módulo.
    $this->postJson("{$this->base}/vacaciones/solicitudes", ['empleado_id' => $this->rosa->id, 'fecha_inicio' => '2026-03-02', 'fecha_fin' => '2026-03-03', 'autorizada' => true])
        ->assertCreated()->assertJsonPath('data.estatus', 'autorizado')->assertJsonPath('data.dias', 2);
});

it('avisa por correo a quien le toca aprobar y al empleado en cada avance', function () {
    Notification::fake();
    $this->rosa->update(['correo' => 'rosa@demo.test']);
    $this->jefe->update(['correo' => 'jefa@demo.test']);
    $this->rh->update(['correo' => 'rh@demo.test']);

    comoEmpleado($this->rosa);
    $id = $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17'])->json('data.id');
    Notification::assertSentTo($this->jefe->usuario, NotificacionVacaciones::class, fn ($n) => $n->tipo === 'por_aprobar' && $n->permiso->id === $id);
    Notification::assertNotSentTo($this->rh, NotificacionVacaciones::class);

    comoEmpleado($this->jefe);
    $this->postJson("/api/v1/mi/equipo/vacaciones/{$id}/aprobacion")->assertOk();
    Notification::assertSentTo($this->rosa->usuario, NotificacionVacaciones::class, fn ($n) => $n->tipo === 'avance' && $n->quien === $this->jefe->usuario->nombre);
    // A RH sí (paso 2); al administrador de la cuenta no, porque hay alguien de RH.
    Notification::assertSentTo($this->rh, NotificacionVacaciones::class, fn ($n) => $n->tipo === 'por_aprobar');
    Notification::assertNotSentTo($this->admin, NotificacionVacaciones::class);

    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/aprobacion", ['comentario' => 'Disfrútalas'])->assertOk();
    Notification::assertSentTo($this->rosa->usuario, NotificacionVacaciones::class, fn ($n) => $n->tipo === 'autorizada' && $n->comentario === 'Disfrútalas');

    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/cancelacion", ['comentario' => 'Cierre anual'])->assertOk();
    Notification::assertSentTo($this->rosa->usuario, NotificacionVacaciones::class, fn ($n) => $n->tipo === 'cancelada');

    // El correo del empleado sale de su expediente si su usuario no tiene correo propio.
    expect($this->rosa->usuario->refresh()->routeNotificationForMail())->toBe('rosa@demo.test');
    $correo = (new NotificacionVacaciones(PermisoLaboral::find($id), 'autorizada'))->toMail($this->rosa->usuario);
    expect($correo->subject)->toBe('Kron: sus vacaciones están autorizadas')
        ->and($correo->introLines[0])->toContain('16/03/2026 al 17/03/2026 (2 días hábiles)');
});

it('reporta el saldo de cada empleado y las vacaciones del periodo', function () {
    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}/periodos", ['aniversario' => 2, 'dias_otorgados' => 14, 'dias_tomados' => 10]);
    $this->postJson("{$this->base}/vacaciones/solicitudes", ['empleado_id' => $this->rosa->id, 'fecha_inicio' => '2026-03-02', 'fecha_fin' => '2026-03-04', 'autorizada' => true])->assertCreated();

    $saldos = collect($this->getJson("{$this->base}/reportes/vacaciones_saldos")->assertOk()->json('filas'))->keyBy('numero_empleado');
    expect($saldos['8'])->toMatchArray([
        'antiguedad' => 3, 'proximo_aniversario' => '01/02/2027', 'otorgado' => 30, 'tomado' => 13, 'comprometido' => 0, 'disponible' => 17,
    ]);

    $periodo = $this->getJson("{$this->base}/reportes/vacaciones?desde=2026-03-01&hasta=2026-03-31")->assertOk()->json('filas');
    expect($periodo)->toHaveCount(1)
        ->and($periodo[0])->toMatchArray(['numero_empleado' => '8', 'fecha_inicio' => '02/03/2026', 'fecha_fin' => '04/03/2026', 'dias' => 3, 'estatus' => 'Autorizadas'])
        ->and($periodo[0]['rh'])->toStartWith('Aprobó');
});

/** Vincula un agente de Microsip a la empresa; devuelve los encabezados con su credencial. */
function agenteVacaciones(): array
{
    Sanctum::actingAs(test()->admin);
    $codigo = test()->postJson(test()->base.'/agentes-microsip', ['nombre' => 'PC de RH'])->json('codigo');
    $token = test()->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => $codigo])->json('token');

    return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
}

/** El agente toma la orden con el código y reporta el resultado. */
function agenteResponde(array $agente, string $codigo, array $resultado): array
{
    app('auth')->forgetGuards();
    $orden = test()->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $codigo], $agente)->assertOk()->json('data');
    test()->postJson("/api/v1/agente-microsip/ordenes/{$orden['id']}/resultado", ['exito' => true, 'resultado' => $resultado], $agente)->assertOk();
    app('auth')->forgetGuards();
    Sanctum::actingAs(test()->rh);

    return $orden;
}

it('con la política documento, lo autorizado se registra en Microsip y la prenómina usa ese documento', function () {
    $agente = agenteVacaciones();
    $this->rosa->update(['clave_externa' => '5001']);
    Sanctum::actingAs($this->admin);
    $this->putJson("{$this->base}/vacaciones/politica", [
        'activo' => true, 'tabla_dias' => [['desde' => 1, 'hasta' => 5, 'dias' => 16]], 'pasos' => ['jefe_directo', 'recursos_humanos'],
        'fecha_corte' => '2026-01-01', 'envio_microsip' => 'documento',
    ])->assertOk();

    Sanctum::actingAs($this->rh);
    $id = $this->postJson("{$this->base}/vacaciones/solicitudes", ['empleado_id' => $this->rosa->id, 'fecha_inicio' => '2026-03-02', 'fecha_fin' => '2026-03-03', 'autorizada' => true])
        ->assertCreated()->assertJsonPath('data.estatus_microsip', 'por_registrar')->json('data.id');
    // Luis no está ligado a Microsip: queda con error.
    $this->postJson("{$this->base}/vacaciones/solicitudes", ['empleado_id' => $this->luis->id, 'fecha_inicio' => '2026-03-05', 'fecha_fin' => '2026-03-05', 'autorizada' => true])
        ->assertCreated()->assertJsonPath('data.estatus_microsip', 'error');

    // Mientras no se registre, la prenómina no exporta a Rosa.
    $this->admin->refresh();
    Sanctum::actingAs($this->admin);
    $rosa = collect($this->getJson("{$this->base}/prenomina?fecha_inicial=2026-03-02&fecha_final=2026-03-08")->json('data.empleados'))->firstWhere('empleado_id', $this->rosa->id);
    expect($rosa['exportable'])->toBeFalse()->and(implode(' ', $rosa['avisos']))->toContain('sin registrar en Microsip');

    Sanctum::actingAs($this->rh);
    $this->getJson("{$this->base}/vacaciones/microsip")->assertOk()->assertJsonCount(2, 'data');
    $alta = $this->postJson("{$this->base}/vacaciones/microsip/registro")->assertCreated()->assertJsonPath('data.cantidad', 1);
    $orden = agenteResponde($agente, $alta->json('codigo'), ['vacaciones' => [
        ['permiso_id' => $id, 'accion' => 'registrar', 'exito' => true, 'vacaciones_id' => 777, 'mensaje' => null],
    ]]);
    expect($orden['contenido']['registrar'])->toBe([['permiso_id' => $id, 'empleado_id' => 5001, 'fecha_inicial' => '2026-03-02', 'fecha_final' => '2026-03-03', 'dias' => 2]]);
    expect(PermisoLaboral::find($id))->estatus_microsip->toBe('registrado')->clave_externa->toBe('777');

    // La prenómina manda el documento registrado (el agente no crea otro).
    Sanctum::actingAs($this->admin);
    $rosa = collect($this->getJson("{$this->base}/prenomina?fecha_inicial=2026-03-02&fecha_final=2026-03-08")->json('data.empleados'))->firstWhere('empleado_id', $this->rosa->id);
    expect($rosa['exportable'])->toBeTrue()
        ->and($rosa['vacaciones'])->toBe([['fecha_inicial' => '2026-03-02', 'fecha_final' => '2026-03-03', 'dias' => 2, 'vacaciones_id' => 777]]);

    // Cancelada en Kron: el siguiente envío la quita de Microsip.
    Sanctum::actingAs($this->rh);
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$id}/cancelacion", ['comentario' => 'Cambio'])->assertOk()->assertJsonPath('data.estatus_microsip', 'por_cancelar');
    $alta = $this->postJson("{$this->base}/vacaciones/microsip/registro", ['ids' => [$id]])->assertCreated();
    $orden = agenteResponde($agente, $alta->json('codigo'), ['vacaciones' => [
        ['permiso_id' => $id, 'accion' => 'cancelar', 'exito' => true, 'vacaciones_id' => 777, 'mensaje' => null],
    ]]);
    expect($orden['contenido']['cancelar'])->toBe([['permiso_id' => $id, 'vacaciones_id' => 777]]);
    expect(PermisoLaboral::find($id))->estatus_microsip->toBe('cancelado')->clave_externa->toBeNull();
});

it('si Microsip no acepta el documento queda con error para reintentar', function () {
    $agente = agenteVacaciones();
    $this->rosa->update(['clave_externa' => '5001']);
    Sanctum::actingAs($this->admin);
    $this->putJson("{$this->base}/vacaciones/politica", [
        'activo' => true, 'tabla_dias' => [['desde' => 1, 'hasta' => 5, 'dias' => 16]], 'pasos' => ['recursos_humanos'], 'fecha_corte' => '2026-01-01', 'envio_microsip' => 'documento',
    ])->assertOk();

    Sanctum::actingAs($this->rh);
    $id = $this->postJson("{$this->base}/vacaciones/solicitudes", ['empleado_id' => $this->rosa->id, 'fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-17', 'autorizada' => true])->json('data.id');
    $alta = $this->postJson("{$this->base}/vacaciones/microsip/registro")->assertCreated();
    agenteResponde($agente, $alta->json('codigo'), ['vacaciones' => [
        ['permiso_id' => $id, 'accion' => 'registrar', 'exito' => false, 'vacaciones_id' => null, 'mensaje' => 'En Microsip tiene 0 días de saldo'],
        ['permiso_id' => 999999, 'accion' => 'registrar', 'exito' => true, 'vacaciones_id' => 1, 'mensaje' => null], // no venía en la orden: se ignora
    ]]);

    expect(PermisoLaboral::find($id))->estatus_microsip->toBe('error')->mensaje_microsip->toContain('0 días de saldo');
    $this->getJson("{$this->base}/vacaciones/microsip")->assertJsonPath('data.0.mensaje_microsip', 'En Microsip tiene 0 días de saldo');
    // Se puede volver a enviar.
    $this->postJson("{$this->base}/vacaciones/microsip/registro")->assertCreated()->assertJsonPath('data.cantidad', 1);
});

it('carga el saldo inicial desde Microsip con revisión previa', function () {
    $agente = agenteVacaciones();
    $this->rosa->update(['clave_externa' => '5001']);

    Sanctum::actingAs($this->rh);
    $alta = $this->postJson("{$this->base}/vacaciones/microsip/saldos")->assertCreated();
    agenteResponde($agente, $alta->json('codigo'), ['periodos' => [
        // Aniversario 2 (Microsip lo abrió dos días después) y 3; un empleado que no está en Kron.
        ['id' => 41, 'empleado_id' => 5001, 'fecha_inicial' => '2025-02-03', 'dias' => 14, 'usados' => 10, 'fecha_caducidad' => null, 'estatus' => 'A'],
        ['id' => 42, 'empleado_id' => 5001, 'fecha_inicial' => '2026-02-01', 'dias' => 16, 'usados' => 3, 'fecha_caducidad' => null, 'estatus' => 'A'],
        ['id' => 50, 'empleado_id' => 9999, 'fecha_inicial' => '2025-06-01', 'dias' => 12, 'usados' => 0, 'fecha_caducidad' => null, 'estatus' => 'A'],
    ]]);
    $orden = OrdenMicrosip::where('tipo', 'saldos_vacaciones')->latest('id')->first();

    $revision = $this->getJson("{$this->base}/vacaciones/microsip/saldos/{$orden->id}")->assertOk()
        ->assertJsonPath('data.resumen.empleados', 1)
        ->assertJsonPath('data.resumen.nuevos', 1)       // aniversario 2
        ->assertJsonPath('data.resumen.actualizados', 1) // aniversario 3: Kron lo había creado sin usados
        ->assertJsonPath('data.empleados.0.disponible_microsip', 17);
    expect($revision->json('data.avisos.0'))->toContain('no están ligados');

    $this->postJson("{$this->base}/vacaciones/microsip/saldos/{$orden->id}/aplicacion")->assertOk()->assertJsonPath('data.resumen.aniversarios', 2);
    $this->postJson("{$this->base}/vacaciones/microsip/saldos/{$orden->id}/aplicacion")->assertStatus(422)->assertJsonPath('codigo', 'IMPORTACION_APLICADA');

    expect($this->rosa->periodosVacaciones()->where('aniversario', 2)->first())
        ->dia_otorgado->toBe(14.0)->dia_tomado_previo->toBe(10.0)->origen->toBe('carga')->clave_externa->toBe('41');
    $this->getJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}")->assertJsonPath('data.saldo.disponible', 17);
    $this->getJson("{$this->base}/vacaciones/politica")->assertJsonPath('data.fecha_corte', '2026-03-09');
});

it('el jefe del departamento aprueba a quien no tiene jefe propio; la excepción por empleado gana', function () {
    // Ana dirige el departamento; Rosa conserva a su jefa propia (excepción) y Luis toma a Ana.
    Sanctum::actingAs($this->admin);
    $anaId = $this->postJson("{$this->base}/empleados", [
        'numero_empleado' => '2', 'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'fecha_alta' => '2016-01-10', 'departamento_id' => $this->departamento->id,
    ])->assertCreated()->json('data.id');
    $ana = Empleado::find($anaId);
    $turno = Turno::where('empresa_id', $this->empresa->id)->value('id');
    $this->postJson("{$this->base}/empleados/{$anaId}/turnos", ['turno_id' => $turno, 'fecha_inicio' => '2026-01-01'])->assertSuccessful();
    app(ServicioCredenciales::class)->generarParaEmpleado($ana, false, $this->admin);
    $ana->refresh();

    $this->putJson("{$this->base}/departamentos/{$this->departamento->id}", ['jefe_empleado_id' => $ana->id])
        ->assertOk()->assertJsonPath('data.jefe_empleado_id', $ana->id);
    $this->getJson("{$this->base}/departamentos")->assertJsonPath('data.0.jefe.nombre', 'Ana Ruiz')->assertJsonPath('data.0.jefe.tiene_usuario', true);

    $this->getJson("{$this->base}/empleados/{$this->luis->id}")
        ->assertJsonPath('data.jefe_directo.nombre', 'Ana Ruiz')->assertJsonPath('data.jefe_directo.origen', 'departamento');
    $this->getJson("{$this->base}/empleados/{$this->rosa->id}")
        ->assertJsonPath('data.jefe_directo.id', $this->jefe->id)->assertJsonPath('data.jefe_directo.origen', 'asignacion');
    // El jefe del departamento no es su propio jefe.
    $this->getJson("{$this->base}/empleados/{$ana->id}")->assertJsonPath('data.jefe_directo', null);

    comoEmpleado($this->luis);
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-16'])
        ->assertCreated()->assertJsonPath('data.paso_actual', 1)->assertJsonPath('data.pasos.0.aprobador', $ana->usuario->nombre);
    comoEmpleado($this->rosa);
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-16'])
        ->assertCreated()->assertJsonPath('data.pasos.0.aprobador', $this->jefe->usuario->nombre);

    // Ana ve en su equipo a Luis (por el departamento), no a Rosa (tiene jefa propia).
    comoEmpleado($ana);
    $this->getJson('/api/v1/mi/vacaciones')->assertJsonPath('data.es_jefe', true);
    $equipo = $this->getJson('/api/v1/mi/equipo/vacaciones')->assertOk();
    expect(collect($equipo->json('data.por_aprobar'))->pluck('empleado.id')->all())->toBe([$this->luis->id]);

    // Sus propias vacaciones no las aprueba ella: el paso del jefe se omite.
    $this->postJson('/api/v1/mi/vacaciones', ['fecha_inicio' => '2026-03-17', 'fecha_fin' => '2026-03-17'])
        ->assertCreated()->assertJsonPath('data.pasos.0.estatus', 'omitido')->assertJsonPath('data.paso_actual', 2);
});

it('las vacaciones pedidas antes de activar el módulo (sin días ni pasos) se muestran, cuentan y se pueden cancelar', function () {
    // Así quedaba una solicitud del flujo genérico de permisos: sólo fechas, sin días hábiles ni pasos de aprobación.
    $vieja = PermisoLaboral::create([
        'empresa_id' => $this->empresa->id, 'empleado_id' => $this->rosa->id,
        'tipo_permiso_id' => app(ServicioVacaciones::class)->tipoVacaciones($this->empresa)->id,
        'fecha_inicio' => '2026-03-16', 'fecha_fin' => '2026-03-18', // lunes a miércoles: 3 días hábiles
        'estatus' => PermisoLaboral::PENDIENTE, 'solicitado_por' => $this->admin->id,
    ]);
    expect($vieja->fresh()->dia)->toBeNull();

    $this->getJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}")
        ->assertOk()
        ->assertJsonPath('data.solicitudes.0.id', $vieja->id)
        ->assertJsonPath('data.solicitudes.0.dias', 3)
        ->assertJsonPath('data.solicitudes.0.pasos', [])
        ->assertJsonPath('data.saldo.comprometido', 3)
        ->assertJsonPath('data.saldo.disponible', 13);

    // Nadie puede aprobarla en el flujo nuevo (no tiene pasos): RH la cancela y los días vuelven a estar disponibles.
    $this->postJson("{$this->base}/vacaciones/solicitudes/{$vieja->id}/cancelacion", ['comentario' => 'Registrada antes del módulo'])
        ->assertOk()->assertJsonPath('data.estatus', PermisoLaboral::CANCELADO);
    $this->getJson("{$this->base}/vacaciones/empleados/{$this->rosa->id}")
        ->assertJsonPath('data.saldo.comprometido', 0)
        ->assertJsonPath('data.saldo.disponible', 16);
});
