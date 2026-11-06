<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\UbicacionLaboral;
use App\Models\Usuario;
use App\Servicios\ServicioCredenciales;
use App\Servicios\ServicioPoliticas;
use Database\Seeders\PermisosSeeder;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

const OFICINA = ['latitud' => 25.6866142, 'longitud' => -100.3161126];
const LEJOS = ['latitud' => 25.7000000, 'longitud' => -100.3161126]; // ~1.5 km al norte

beforeEach(function () {
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-02 15:00:00'); // lunes 09:00 en Ciudad de México

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['zona_horaria' => 'America/Mexico_City']);
    $this->departamento = Departamento::factory()->for($this->empresa)->create();
    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";

    Sanctum::actingAs($this->admin);
    $id = $this->postJson("{$this->base}/empleados", [
        'numero_empleado' => '7', 'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'fecha_alta' => '2026-01-01',
        'departamento_id' => $this->departamento->id,
    ])->json('data.id');

    $this->empleado = Empleado::find($id);
    app(ServicioCredenciales::class)->generarParaEmpleado($this->empleado, false, $this->admin);
    $this->usuarioEmpleado = $this->empleado->refresh()->usuario;
    Sanctum::actingAs($this->usuarioEmpleado);
});

function checar(array $datos = []): TestResponse
{
    return test()->postJson('/api/v1/mi/checadas', [
        'clave_idempotencia' => (string) Str::uuid(),
        'metodo' => 'gps',
        ...OFICINA,
        'precision_metro' => 12,
        ...$datos,
    ]);
}

/** Excepción de política para el empleado de la prueba. */
function politicaEmpleado(array $reglas): void
{
    app(ServicioPoliticas::class)->crearExcepcion(test()->empresa, 'empleado', test()->empleado->id, $reglas, test()->admin);
}

it('registra la entrada con GPS y un reintento con la misma clave no la duplica', function () {
    $clave = (string) Str::uuid();

    $primera = checar(['clave_idempotencia' => $clave])
        ->assertCreated()
        ->assertJsonPath('data.tipo', 'entrada')
        ->assertJsonPath('data.estatus', 'aceptado')
        ->assertJsonPath('data.fecha_hora', '2026-03-02T09:00:00-06:00');

    checar(['clave_idempotencia' => $clave])->assertOk()->assertJsonPath('data.id', $primera->json('data.id'));

    expect(EventoAsistencia::count())->toBe(1);

    $this->getJson('/api/v1/mi/asistencia')
        ->assertOk()
        ->assertJsonPath('data.estado', 'trabajando')
        ->assertJsonPath('data.siguientes', ['salida'])
        ->assertJsonCount(1, 'data.eventos')
        ->assertJsonPath('data.politica.metodos', ['boton', 'gps']);
});

it('no acepta dos entradas seguidas', function () {
    checar()->assertCreated();

    $this->travel(2)->minutes();
    checar(['tipo' => 'entrada'])->assertStatus(422)
        ->assertJsonPath('codigo', 'SECUENCIA_INVALIDA')
        ->assertJsonPath('mensaje', 'Ya registró su entrada a las 09:00.');

    checar()->assertCreated()->assertJsonPath('data.tipo', 'salida');
});

it('sigue la secuencia de comida cuando la política la registra por checada', function () {
    politicaEmpleado(['modalidad_comida' => 'por_checada']);

    checar()->assertCreated();
    $this->getJson('/api/v1/mi/asistencia')->assertJsonPath('data.siguientes', ['salida', 'salida_comida']);

    $this->travel(4)->hours();
    checar(['tipo' => 'salida_comida'])->assertCreated();
    $this->getJson('/api/v1/mi/asistencia')->assertJsonPath('data.estado', 'en_comida');

    $this->travel(1)->hours();
    checar()->assertCreated()->assertJsonPath('data.tipo', 'regreso_comida');
    $this->travel(4)->hours();
    checar()->assertCreated()->assertJsonPath('data.tipo', 'salida');

    $this->getJson('/api/v1/mi/asistencia')->assertJsonPath('data.estado', 'jornada_terminada');
});

it('valida geocerca, precisión y método según la política', function () {
    $oficina = UbicacionLaboral::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    politicaEmpleado(['restringe_ubicacion' => true, 'ubicacion_ids' => [$oficina->id], 'precision_maxima_metro' => 50]);

    checar(LEJOS)->assertStatus(422)
        ->assertJsonPath('codigo', 'FUERA_DE_UBICACION')
        ->assertJsonPath('mensaje', 'Está a 1.5 km de Planta; debe estar a menos de 150 m.');
    checar(['precision_metro' => 80])->assertStatus(422)->assertJsonPath('codigo', 'PRECISION_INSUFICIENTE');
    // Con la ubicación restringida, el botón también necesita la ubicación.
    checar(['metodo' => 'boton', 'latitud' => null, 'longitud' => null])->assertStatus(422)->assertJsonPath('codigo', 'UBICACION_REQUERIDA');

    expect(EventoAsistencia::count())->toBe(0);

    checar()->assertCreated()
        ->assertJsonPath('data.ubicacion.nombre', 'Planta')
        ->assertJsonPath('data.es_dentro_geocerca', true);
});

it('distingue las checadas del portal web y no acepta otros orígenes', function () {
    checar(['origen' => 'kiosco'])->assertUnprocessable()->assertJsonValidationErrors('origen', 'errores');

    checar(['origen' => 'web'])->assertCreated()->assertJsonPath('data.origen', 'web');
    checar()->assertCreated()->assertJsonPath('data.origen', 'movil');
});

it('rechaza un método que la política no permite', function () {
    politicaEmpleado(['permite_gps' => false]);

    checar()->assertStatus(422)->assertJsonPath('codigo', 'METODO_NO_PERMITIDO');
    checar(['metodo' => 'boton'])->assertCreated();
});

it('sincroniza lo guardado sin conexión con la hora del teléfono y sin duplicar al reenviar', function () {
    $oficina = UbicacionLaboral::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    politicaEmpleado(['restringe_ubicacion' => true, 'ubicacion_ids' => [$oficina->id]]);
    $this->travelTo('2026-03-03 01:00:00'); // ya de noche: el teléfono recuperó la señal

    $lote = ['checadas' => [
        // Llegan desordenadas: el servidor las procesa por hora.
        ['clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'gps', 'es_fuera_linea' => true,
            'fecha_hora_dispositivo' => '2026-03-02T17:30:00-06:00', ...LEJOS, 'precision_metro' => 10],
        ['clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'gps', 'es_fuera_linea' => true,
            'fecha_hora_dispositivo' => '2026-03-02T08:00:00-06:00', ...OFICINA, 'precision_metro' => 10],
    ]];

    $respuesta = $this->postJson('/api/v1/mi/checadas/sincronizacion', $lote)->assertOk();

    expect($respuesta->json('data.0.evento.tipo'))->toBe('entrada')
        ->and($respuesta->json('data.0.estatus'))->toBe('aceptado')
        ->and($respuesta->json('data.0.evento.fecha_hora'))->toBe('2026-03-02T08:00:00-06:00')
        // Fuera de la geocerca y sin conexión: no se rechaza, la revisa una persona.
        ->and($respuesta->json('data.1.estatus'))->toBe('pendiente_revision')
        ->and($respuesta->json('data.1.evento.codigo_motivo'))->toBe('FUERA_DE_UBICACION');

    $this->postJson('/api/v1/mi/checadas/sincronizacion', $lote)->assertOk();
    expect(EventoAsistencia::count())->toBe(2);
});

it('manda a revisión lo fuera de línea si la política no lo permite o el reloj no cuadra', function () {
    politicaEmpleado(['permite_fuera_linea' => false]);

    $this->postJson('/api/v1/mi/checadas/sincronizacion', ['checadas' => [
        ['clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'boton', 'es_fuera_linea' => true,
            'fecha_hora_dispositivo' => '2026-03-02T08:58:00-06:00'],
        ['clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'boton', 'es_fuera_linea' => true,
            'fecha_hora_dispositivo' => '2026-03-02T12:00:00-06:00'],
    ]])
        ->assertJsonPath('data.0.evento.codigo_motivo', 'FUERA_LINEA_NO_PERMITIDO')
        ->assertJsonPath('data.1.estatus', 'pendiente_revision')
        ->assertJsonPath('data.1.evento.motivo', 'Su política no permite checar sin conexión. La hora del teléfono está adelantada respecto al servidor.');
});

it('recursos humanos revisa pendientes, anula y captura checadas manuales', function () {
    politicaEmpleado(['permite_fuera_linea' => false]);
    $this->postJson('/api/v1/mi/checadas/sincronizacion', ['checadas' => [
        ['clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'boton', 'es_fuera_linea' => true,
            'fecha_hora_dispositivo' => '2026-03-02T08:55:00-06:00'],
    ]]);

    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    Sanctum::actingAs($rh);

    $lista = $this->getJson("{$this->base}/eventos-asistencia")
        ->assertOk()
        ->assertJsonPath('meta.pendientes', 1)
        ->assertJsonPath('data.0.empleado.numero_empleado', '7');
    $pendiente = $lista->json('data.0.id');

    $this->postJson("{$this->base}/eventos-asistencia/{$pendiente}/revision", ['decision' => 'rechazar'])
        ->assertStatus(422)->assertJsonValidationErrors(['comentario'], 'errores');
    $this->postJson("{$this->base}/eventos-asistencia/{$pendiente}/revision", ['decision' => 'aceptar'])
        ->assertOk()
        ->assertJsonPath('data.estatus', 'aceptado')
        ->assertJsonPath('data.revisado_por', $rh->nombre);

    // Corrección: la entrada real fue a las 08:30; la original queda anulada y ligada.
    $nueva = $this->postJson("{$this->base}/eventos-asistencia", [
        'empleado_id' => $this->empleado->id, 'tipo' => 'entrada', 'fecha_hora' => '2026-03-02 08:30',
        'motivo' => 'Reloj del teléfono atrasado', 'reemplaza_id' => $pendiente,
    ])->assertCreated()
        ->assertJsonPath('data.origen', 'manual')
        ->assertJsonPath('data.evento_origen_id', $pendiente)
        ->assertJsonPath('data.fecha_hora', '2026-03-02T08:30:00-06:00');

    expect(EventoAsistencia::find($pendiente)->estatus)->toBe('anulado');

    $this->postJson("{$this->base}/eventos-asistencia", [
        'empleado_id' => $this->empleado->id, 'tipo' => 'salida', 'fecha_hora' => '2026-03-02 18:00', 'motivo' => 'Olvido',
    ])->assertStatus(422)->assertJsonPath('codigo', 'FECHA_FUTURA');

    $this->postJson("{$this->base}/eventos-asistencia/{$nueva->json('data.id')}/anulacion", ['motivo' => 'Duplicada'])
        ->assertOk()->assertJsonPath('data.estatus', 'anulado');
});

it('el supervisor consulta pero no corrige, y nadie ve checadas fuera de su ámbito', function () {
    checar()->assertCreated();
    $evento = EventoAsistencia::first();

    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    $otro = Departamento::factory()->for($this->empresa)->create();
    $supervisor->ambitos()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'departamento', 'referencia_id' => $otro->id]);
    Sanctum::actingAs($supervisor);

    $this->getJson("{$this->base}/eventos-asistencia")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("{$this->base}/eventos-asistencia/{$evento->id}/anulacion", ['motivo' => 'x'])->assertForbidden();
});

it('sólo los empleados pueden usar las rutas de checada propia', function () {
    Sanctum::actingAs($this->admin);

    checar()->assertForbidden()->assertJsonPath('codigo', 'SIN_EMPLEADO');
});
