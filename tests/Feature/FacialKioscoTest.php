<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Models\PerfilFacial;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\UbicacionLaboral;
use App\Models\Usuario;
use App\Models\VerificacionFacial;
use App\Servicios\Facial\ProveedorFacial;
use App\Servicios\ServicioCredenciales;
use App\Servicios\ServicioPoliticas;
use Database\Seeders\PermisosSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ProveedorFacialFalso;

const ANA = 201;
const LUIS = 202;
const DESCONOCIDO = 250;

beforeEach(function () {
    $this->app->instance(ProveedorFacial::class, new ProveedorFacialFalso);
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-03-02 15:00:00'); // lunes 09:00 en Ciudad de México

    $this->cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($this->cuenta)->for(Plan::factory()->create(['limite_empleado' => 50]))->create();
    $this->empresa = Empresa::factory()->for($this->cuenta)->create(['zona_horaria' => 'America/Mexico_City']);
    $departamento = Departamento::factory()->for($this->empresa)->create();
    $this->admin = Usuario::factory()->for($this->cuenta)->administradorCuenta()->create();
    $this->base = "/api/v1/empresas/{$this->empresa->id}";
    Sanctum::actingAs($this->admin);

    $alta = fn (string $numero, string $nombre) => Empleado::find($this->postJson("{$this->base}/empleados", [
        'numero_empleado' => $numero, 'nombre' => $nombre, 'apellido_paterno' => 'Prueba', 'fecha_alta' => '2026-01-01',
        'departamento_id' => $departamento->id,
    ])->json('data.id'));
    $this->ana = $alta('1', 'Ana');
    $this->luis = $alta('2', 'Luis');
});

/** Fotos falsas: una por giro (0 = de frente). */
function rostro(int $persona, array $giros = [0]): array
{
    return array_map(fn ($giro) => UploadedFile::fake()->image(Str::random(6).'.jpg', $persona, 500 + (int) round($giro * 100)), $giros);
}

function registrarRostro(Empleado $empleado, array $fotos, bool $acepta = true)
{
    return test()->post(test()->base."/empleados/{$empleado->id}/perfil-facial", ['fotos' => $fotos, 'acepta_aviso' => $acepta ? '1' : '0'], ['Accept' => 'application/json']);
}

/** Excepción de política sólo para ese empleado (desde ayer, para que aplique hoy). */
function politicaDe(Empleado $empleado, array $reglas): void
{
    test()->travelTo('2026-03-01 15:00:00');
    app(ServicioPoliticas::class)->crearExcepcion(test()->empresa, 'empleado', $empleado->id, $reglas, test()->admin);
    test()->travelTo('2026-03-02 15:00:00');
}

it('registra el rostro con consentimiento, rechaza fotos mezcladas y duplicados, y lo revoca', function () {
    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]), acepta: false)
        ->assertStatus(422)->assertJsonValidationErrors(['acepta_aviso'], 'errores');
    registrarRostro($this->ana, rostro(ANA, [0, 0.1]))->assertStatus(422)->assertJsonValidationErrors(['fotos'], 'errores');
    registrarRostro($this->ana, [...rostro(ANA, [0, 0.1]), ...rostro(LUIS)])->assertStatus(422)->assertJsonPath('codigo', 'FOTOS_INCONSISTENTES');
    registrarRostro($this->ana, [...rostro(ANA, [0, 0.1]), UploadedFile::fake()->image('x.jpg', 10, 500)])
        ->assertStatus(422)->assertJsonPath('codigo', 'ROSTRO_NO_DETECTADO')->assertJsonPath('mensaje', fn ($m) => str_starts_with($m, 'Foto 3:'));

    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertCreated()->assertJsonPath('data.muestra', 3);

    // La plantilla se guarda cifrada.
    $crudo = DB::table('perfiles_faciales')->value('plantilla');
    expect($crudo)->not->toContain('1.0')->and(PerfilFacial::first()->plantilla)->toHaveCount(3);

    registrarRostro($this->luis, rostro(ANA, [0, 0.1, -0.1]))->assertStatus(422)->assertJsonPath('codigo', 'ROSTRO_DUPLICADO');

    $this->getJson("{$this->base}/empleados/{$this->ana->id}/perfil-facial")->assertOk()->assertJsonPath('data.perfil.muestra', 3);
    $this->deleteJson("{$this->base}/empleados/{$this->ana->id}/perfil-facial", ['motivo' => 'Lo pidió la empleada'])->assertNoContent();

    expect(PerfilFacial::first()->estatus)->toBe('revocado')->and(DB::table('perfiles_faciales')->value('plantilla'))->toBeNull();
    $this->getJson("{$this->base}/empleados/{$this->ana->id}/perfil-facial")->assertJsonPath('data.perfil', null);
});

it('verifica en la app que el rostro sea del empleado', function () {
    politicaDe($this->ana, ['permite_facial' => true, 'permite_gps' => false, 'permite_boton' => false]);
    app(ServicioCredenciales::class)->generarParaEmpleado($this->ana, false, $this->admin);
    $checar = fn (array $fotos) => $this->post('/api/v1/mi/checadas', [
        'clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'facial', 'fotos' => $fotos,
    ], ['Accept' => 'application/json']);

    Sanctum::actingAs($this->ana->refresh()->usuario);
    $checar(rostro(ANA))->assertStatus(422)->assertJsonPath('codigo', 'SIN_PERFIL_FACIAL');

    Sanctum::actingAs($this->admin);
    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertCreated();
    Sanctum::actingAs($this->ana->usuario);

    $this->getJson('/api/v1/mi/asistencia')->assertJsonPath('data.perfil_facial', true)->assertJsonPath('data.politica.metodos', ['facial']);

    $checar(rostro(LUIS))->assertStatus(422)->assertJsonPath('codigo', 'ROSTRO_NO_COINCIDE');
    $checar(rostro(ANA))->assertCreated()->assertJsonPath('data.metodo', 'facial');

    expect(VerificacionFacial::pluck('resultado')->all())->toBe(['sin_perfil', 'no_coincide', 'coincide'])
        ->and(EventoAsistencia::sole()->verificacion_facial_id)->toBe(VerificacionFacial::latest('id')->value('id'));
});

it('exige girar la cabeza cuando la política pide prueba de vida', function () {
    politicaDe($this->ana, ['permite_facial' => true, 'requiere_prueba_vida' => true]);
    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertCreated();
    app(ServicioCredenciales::class)->generarParaEmpleado($this->ana, false, $this->admin);
    Sanctum::actingAs($this->ana->refresh()->usuario);

    $checar = fn (array $fotos) => $this->post('/api/v1/mi/checadas', [
        'clave_idempotencia' => (string) Str::uuid(), 'metodo' => 'facial', 'fotos' => $fotos,
    ], ['Accept' => 'application/json']);

    $checar(rostro(ANA))->assertStatus(422)->assertJsonPath('codigo', 'PRUEBA_VIDA_FALLIDA');
    $checar(rostro(ANA, [0, 0.05, 0]))->assertStatus(422)->assertJsonPath('codigo', 'PRUEBA_VIDA_FALLIDA');
    // Cambiar de persona entre capturas tampoco pasa.
    $checar([...rostro(ANA, [0, 0.2]), ...rostro(LUIS, [-0.2])])->assertStatus(422)->assertJsonPath('codigo', 'PRUEBA_VIDA_FALLIDA');

    $checar(rostro(ANA, [0, 0.2, -0.2]))->assertCreated()->assertJsonPath('data.metodo', 'facial');
    expect(VerificacionFacial::latest('id')->value('giro_cabeza'))->toBe(0.4);
});

it('vincula un kiosco con un código de un solo uso e identifica al empleado entre todos', function () {
    $planta = UbicacionLaboral::factory()->for($this->empresa)->create(['nombre' => 'Planta']);
    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertCreated();
    registrarRostro($this->luis, rostro(LUIS, [0, 0.1, -0.1]))->assertCreated();

    $alta = $this->postJson("{$this->base}/kioscos", ['nombre' => 'Entrada principal', 'ubicacion_laboral_id' => $planta->id])
        ->assertCreated()->assertJsonPath('data.vinculado', false);
    $codigo = $alta->json('codigo');
    expect($codigo)->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/');

    $token = $this->postJson('/api/v1/kiosco/vinculacion', ['codigo' => strtolower($codigo)])
        ->assertCreated()->assertJsonPath('kiosco.nombre', 'Entrada principal')->json('token');
    $this->postJson('/api/v1/kiosco/vinculacion', ['codigo' => $codigo])->assertStatus(422)->assertJsonPath('codigo', 'CODIGO_INVALIDO');

    $this->app['auth']->forgetGuards();
    $kiosco = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    $this->getJson('/api/v1/kiosco/estado', $kiosco)->assertOk()->assertJsonPath('data.empresa', $this->empresa->nombre);

    $checar = fn (array $fotos) => $this->post('/api/v1/kiosco/checadas', ['clave_idempotencia' => (string) Str::uuid(), 'fotos' => $fotos], $kiosco);

    // La política base no permite kiosco.
    $checar(rostro(LUIS, [0, 0.2, -0.2]))->assertStatus(422)->assertJsonPath('codigo', 'METODO_NO_PERMITIDO');

    politicaDe($this->luis, ['permite_kiosco' => true]);
    $checar(rostro(DESCONOCIDO, [0, 0.2, -0.2]))->assertStatus(422)->assertJsonPath('codigo', 'NO_IDENTIFICADO');
    $checar(rostro(LUIS, [0, 0.2, -0.2]))
        ->assertCreated()
        ->assertJsonPath('empleado.numero_empleado', '2')
        ->assertJsonPath('data.origen', 'kiosco')
        ->assertJsonPath('data.tipo', 'entrada')
        ->assertJsonPath('data.ubicacion.nombre', 'Planta');

    // Si sigue frente a la cámara, no se le registra otra checada enseguida (sería su salida).
    $checar(rostro(LUIS, [0, 0.2, -0.2]))
        ->assertStatus(422)
        ->assertJsonPath('codigo', 'CHECADA_RECIENTE')
        ->assertJsonPath('tipo', 'entrada');
    expect(EventoAsistencia::where('empleado_id', $this->luis->id)->count())->toBe(1);

    // Pasado el intervalo, ya puede checar su salida.
    $this->travel(config('facial.minutos_entre_checadas_kiosco') + 1)->minutes();
    $checar(rostro(LUIS, [0, 0.2, -0.2]))->assertCreated()->assertJsonPath('data.tipo', 'salida');

    // Desactivado, su credencial deja de servir.
    $id = $alta->json('data.id');
    Sanctum::actingAs($this->admin);
    $this->putJson("{$this->base}/kioscos/{$id}", ['activo' => false])->assertOk()->assertJsonPath('data.vinculado', false);
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/kiosco/estado', $kiosco)->assertStatus(401)->assertJsonPath('codigo', 'KIOSCO_NO_AUTORIZADO');
});

it('el kiosco detecta si hay un rostro frente a la cámara sin guardar nada', function () {
    $codigo = $this->postJson("{$this->base}/kioscos", ['nombre' => 'Entrada'])->json('codigo');
    $token = $this->postJson('/api/v1/kiosco/vinculacion', ['codigo' => $codigo])->json('token');
    $this->app['auth']->forgetGuards();
    $kiosco = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    $detectar = fn ($foto, array $encabezados) => $this->post('/api/v1/kiosco/deteccion', ['foto' => $foto], $encabezados);
    $verificacionesAntes = VerificacionFacial::count();

    $detectar(rostro(ANA)[0], $kiosco)->assertOk()->assertJsonPath('data.rostro', true);
    $detectar(UploadedFile::fake()->image('x.jpg', 10, 500), $kiosco)
        ->assertOk()
        ->assertJsonPath('data.rostro', false)
        ->assertJsonPath('data.codigo', 'ROSTRO_NO_DETECTADO');

    // Sólo detecta: no identifica ni registra nada.
    expect(VerificacionFacial::count())->toBe($verificacionesAntes)
        ->and(EventoAsistencia::count())->toBe(0);

    $this->app['auth']->forgetGuards();
    $detectar(rostro(ANA)[0], ['Accept' => 'application/json'])->assertUnauthorized();
});

it('un kiosco deja de funcionar si la cuenta se suspende', function () {
    $codigo = $this->postJson("{$this->base}/kioscos", ['nombre' => 'Entrada'])->json('codigo');
    $token = $this->postJson('/api/v1/kiosco/vinculacion', ['codigo' => $codigo])->json('token');
    $kiosco = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

    $this->getJson('/api/v1/kiosco/estado', $kiosco)->assertOk();

    $this->cuenta->update(['estatus' => 'suspendida']);
    $this->getJson('/api/v1/kiosco/estado', $kiosco)->assertStatus(423)->assertJsonPath('codigo', 'CUENTA_SUSPENDIDA');
});

it('sólo quien puede registrar rostros y administrar kioscos accede a esas funciones', function () {
    $supervisor = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($supervisor, 'supervisor', $this->empresa);
    Sanctum::actingAs($supervisor);

    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertForbidden();
    $this->getJson("{$this->base}/kioscos")->assertForbidden();

    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    Sanctum::actingAs($rh);
    registrarRostro($this->ana, rostro(ANA, [0, 0.1, -0.1]))->assertCreated();
});
