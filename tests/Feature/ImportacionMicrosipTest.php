<?php

use App\Models\Cuenta;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use App\Models\OrdenMicrosip;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Servicios\ServicioEmpleados;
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

    $codigo = $this->postJson("{$this->base}/agentes-microsip", ['nombre' => 'PC de RH'])->assertCreated()->json('codigo');
    $token = $this->postJson('/api/v1/agente-microsip/vinculacion', ['codigo' => $codigo])->assertCreated()->json('token');
    $this->agente = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
});

/** Lo que el agente leería de Microsip. */
function microsip(array $empleados, array $departamentos = [['id' => 10, 'nombre' => 'VENTAS'], ['id' => 11, 'nombre' => 'Producción']]): array
{
    return [
        'departamentos' => $departamentos,
        'puestos' => [['id' => 20, 'nombre' => 'Vendedor']],
        'empleados' => array_map(fn ($e) => [
            'apellido_materno' => null, 'rfc' => null, 'curp' => null, 'nss' => null,
            'fecha_ingreso' => '2024-05-01', 'estatus' => 'A', 'departamento_id' => 10, 'puesto_id' => 20,
            ...$e,
        ], $empleados),
    ];
}

/** Portal → código → el agente toma la orden y sube lo leído. Devuelve el id de la importación. */
function importarDeMicrosip(array $leido): int
{
    $alta = test()->postJson(test()->base.'/importaciones-microsip')->assertCreated();

    app('auth')->forgetGuards();
    test()->postJson('/api/v1/agente-microsip/ordenes/toma', ['codigo' => $alta->json('codigo')], test()->agente)
        ->assertOk()->assertJsonPath('data.tipo', 'importar')->assertJsonPath('data.nomina_id', null);
    test()->postJson("/api/v1/agente-microsip/ordenes/{$alta->json('data.id')}/resultado", ['exito' => true, 'resultado' => $leido], test()->agente)
        ->assertOk();
    Sanctum::actingAs(test()->admin);

    return $alta->json('data.id');
}

function altaEnKron(string $numero, array $datos = [], array $asignacion = []): Empleado
{
    return app(ServicioEmpleados::class)->alta(test()->empresa, [
        'numero_empleado' => $numero, 'nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'fecha_alta' => '2024-05-01', ...$datos,
    ], $asignacion, test()->admin);
}

it('la primera importación liga por número y nombre, da de alta lo nuevo y deja las bajas por revisar', function () {
    $ventas = $this->empresa->departamentos()->create(['nombre' => 'Ventas']);
    $juan = altaEnKron('102', [], ['departamento_id' => $ventas->id]);
    $ana = altaEnKron('105', ['nombre' => 'Ana']);
    $sinMicrosip = altaEnKron('999', ['nombre' => 'Luis']);

    $id = importarDeMicrosip(microsip([
        // Ya existe: se liga por número; el nombre en mayúsculas no cuenta como cambio, el RFC sí.
        ['id' => 5001, 'numero' => 102, 'nombres' => 'JUAN', 'apellido_paterno' => 'PEREZ', 'rfc' => 'PEXJ800101AB1', 'puesto_id' => null],
        // Nuevo, con NSS inválido (se omite con aviso).
        ['id' => 5002, 'numero' => 103, 'nombres' => 'María', 'apellido_paterno' => 'López', 'nss' => '123', 'departamento_id' => 11],
        // De baja en Microsip y sin registro en Kron: se ignora.
        ['id' => 5003, 'numero' => 104, 'nombres' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'estatus' => 'B'],
        // De baja en Microsip, activa en Kron: por revisar.
        ['id' => 5004, 'numero' => 105, 'nombres' => 'Ana', 'apellido_paterno' => 'Pérez', 'estatus' => 'B'],
    ]));

    $this->getJson("{$this->base}/importaciones-microsip/{$id}")
        ->assertOk()
        ->assertJsonPath('data.aplicada', false)
        ->assertJsonPath('data.resumen.nuevos', 1)
        ->assertJsonPath('data.resumen.actualizados', 1)
        ->assertJsonPath('data.resumen.por_revisar', 1)
        ->assertJsonPath('data.resumen.sin_microsip', 1)
        ->assertJsonPath('data.resumen.departamentos_nuevos', 1)
        ->assertJsonPath('data.resumen.puestos_nuevos', 1)
        ->assertJsonPath('data.resumen.errores', 0)
        ->assertJsonPath('data.nuevos.0.numero', '103')
        ->assertJsonPath('data.nuevos.0.departamento', 'Producción')
        ->assertJsonPath('data.cambios.0.ligado_por_numero', true)
        ->assertJsonPath('data.cambios.0.campos', [['campo' => 'rfc', 'actual' => null, 'nuevo' => 'PEXJ800101AB1']])
        ->assertJsonPath('data.por_revisar.0.empleado_id', $ana->id)
        ->assertJsonPath('data.sin_microsip.0.empleado_id', $sinMicrosip->id)
        ->assertJsonPath('data.catalogos_nuevos', ['departamentos' => ['Producción'], 'puestos' => ['Vendedor']])
        ->assertJsonPath('data.avisos.0.campo', 'nss');

    $this->postJson("{$this->base}/importaciones-microsip/{$id}/aplicacion")
        ->assertOk()->assertJsonPath('data.resumen.nuevos', 1);

    expect($juan->refresh())->clave_externa->toBe('5001')->rfc->toBe('PEXJ800101AB1')->nombre->toBe('Juan');
    expect($ventas->refresh()->clave_externa)->toBe('10');
    $maria = Empleado::where('clave_externa', '5002')->firstOrFail();
    expect($maria)->numero_empleado->toBe('103')->nss->toBeNull()->fecha_alta->toDateString()->toBe('2024-05-01');
    expect($maria->asignacionVigente->departamento)->nombre->toBe('Producción')->clave_externa->toBe('11');
    expect($maria->asignacionVigente->puesto->clave_externa)->toBe('20');
    expect($ana->refresh()->estaEnAlta())->toBeTrue(); // las bajas no se aplican solas
    expect(Empleado::where('numero_empleado', '104')->exists())->toBeFalse();

    // Ya aplicada: no se repite y lo leído (datos personales) ya no se guarda.
    $this->postJson("{$this->base}/importaciones-microsip/{$id}/aplicacion")->assertStatus(422)->assertJsonPath('codigo', 'IMPORTACION_APLICADA');
    expect(OrdenMicrosip::find($id)->resultado)->toBe(['resumen' => OrdenMicrosip::find($id)->resultado['resumen']]);
    $this->getJson("{$this->base}/importaciones-microsip/{$id}")->assertOk()->assertJsonPath('data.aplicada', true);
});

it('las siguientes importaciones actualizan por clave de Microsip sin duplicar', function () {
    $leido = [
        ['id' => 5001, 'numero' => 102, 'nombres' => 'Juan', 'apellido_paterno' => 'Pérez'],
        ['id' => 5002, 'numero' => 103, 'nombres' => 'María', 'apellido_paterno' => 'López'],
    ];
    $this->postJson("{$this->base}/importaciones-microsip/".importarDeMicrosip(microsip($leido)).'/aplicacion')->assertOk();

    // Sin cambios en Microsip, nada que aplicar.
    $id = importarDeMicrosip(microsip($leido));
    $this->getJson("{$this->base}/importaciones-microsip/{$id}")
        ->assertJsonPath('data.resumen.nuevos', 0)->assertJsonPath('data.resumen.actualizados', 0)->assertJsonPath('data.resumen.sin_cambios', 2);

    // Al día siguiente María cambia de departamento y de apellido en Microsip.
    $this->travel(1)->day();
    $leido[1] = [...$leido[1], 'apellido_paterno' => 'López Ortiz', 'departamento_id' => 11];
    $otra = importarDeMicrosip(microsip($leido));
    // Pedir otra importación descarta lo leído en la anterior sin aplicar.
    expect(OrdenMicrosip::find($id)->resultado)->toBeNull();
    $this->getJson("{$this->base}/importaciones-microsip/{$id}")->assertStatus(422)->assertJsonPath('codigo', 'IMPORTACION_NO_DISPONIBLE');

    $this->postJson("{$this->base}/importaciones-microsip/{$otra}/aplicacion")
        ->assertOk()->assertJsonPath('data.resumen.actualizados', 1)->assertJsonPath('data.resumen.departamentos_nuevos', 1);

    expect(Empleado::where('empresa_id', $this->empresa->id)->count())->toBe(2);
    $maria = Empleado::where('clave_externa', '5002')->firstOrFail();
    expect($maria->apellido_paterno)->toBe('López Ortiz');
    expect($maria->asignacionVigente)->fecha_inicio->toDateString()->toBe('2026-03-03')->departamento->nombre->toBe('Producción');
    expect($maria->asignaciones()->count())->toBe(2);
});

it('no aplica nada si hay errores, ni lo leído hace más de un día', function () {
    $eliminado = altaEnKron('103', ['nombre' => 'Rosa']);
    $eliminado->delete();

    $id = importarDeMicrosip(microsip([
        ['id' => 5001, 'numero' => 102, 'nombres' => 'Juan', 'apellido_paterno' => 'Pérez'],
        ['id' => 5002, 'numero' => 103, 'nombres' => 'María', 'apellido_paterno' => 'López'],
    ]));

    $this->getJson("{$this->base}/importaciones-microsip/{$id}")
        ->assertJsonPath('data.resumen.errores', 1)->assertJsonPath('data.errores.0.numero', '103');
    $this->postJson("{$this->base}/importaciones-microsip/{$id}/aplicacion")
        ->assertStatus(422)->assertJsonPath('codigo', 'IMPORTACION_CON_ERRORES')->assertJsonPath('errores.0.campo', 'numero');
    expect(Empleado::where('numero_empleado', '102')->exists())->toBeFalse(); // todo o nada

    $sinErrores = importarDeMicrosip(microsip([['id' => 5001, 'numero' => 102, 'nombres' => 'Juan', 'apellido_paterno' => 'Pérez']]));
    $this->travel(25)->hours();
    $this->postJson("{$this->base}/importaciones-microsip/{$sinErrores}/aplicacion")
        ->assertStatus(422)->assertJsonPath('codigo', 'IMPORTACION_VENCIDA');
});

it('importar requiere su propia ruta y lo leído de otra empresa no se ve', function () {
    // La ruta de órdenes de nómina (permiso microsip.exportar) no crea importaciones.
    $this->postJson("{$this->base}/ordenes-microsip", ['tipo' => 'importar', 'nomina_id' => 1])->assertStatus(422);

    $id = importarDeMicrosip(microsip([['id' => 5001, 'numero' => 102, 'nombres' => 'Juan', 'apellido_paterno' => 'Pérez']]));
    $otraEmpresa = Empresa::factory()->for($this->cuenta)->create();
    $this->getJson("/api/v1/empresas/{$otraEmpresa->id}/importaciones-microsip/{$id}")->assertNotFound();

    // Una orden de exportar no se puede ver ni aplicar como importación.
    $exportar = $this->postJson("{$this->base}/ordenes-microsip", ['tipo' => 'revertir', 'nomina_id' => 1])->json('data.id');
    $this->getJson("{$this->base}/importaciones-microsip/{$exportar}")->assertNotFound()->assertJsonPath('codigo', 'ORDEN_INVALIDA');
});

it('da de baja en Kron a quien se dio de baja en Microsip, con la fecha y causa de su liquidación', function () {
    $rosa = altaEnKron('102', ['nombre' => 'Rosa']);
    $luis = altaEnKron('103', ['nombre' => 'Luis']);
    $ana = altaEnKron('104', ['nombre' => 'Ana']);
    $pedro = altaEnKron('105', ['nombre' => 'Pedro']);

    // Luis checó en Kron después de la fecha de su liquidación: no se le da de baja solo.
    Jornada::create([
        'empresa_id' => $this->empresa->id, 'empleado_id' => $luis->id, 'fecha' => '2026-02-20', 'es_vigente' => true,
        'tipo_dia' => 'laboral', 'estatus' => 'completa', 'minuto_trabajado' => 480, 'huella' => sha1('luis'),
    ]);

    $id = importarDeMicrosip(microsip([
        ['id' => 5001, 'numero' => 102, 'nombres' => 'Rosa', 'apellido_paterno' => 'Pérez', 'estatus' => 'B', 'fecha_baja' => '2026-02-15', 'causa_baja' => '2'],
        ['id' => 5002, 'numero' => 103, 'nombres' => 'Luis', 'apellido_paterno' => 'Pérez', 'estatus' => 'B', 'fecha_baja' => '2026-02-15', 'causa_baja' => '2'],
        // Sin nómina de liquidación en Microsip: no se sabe la fecha.
        ['id' => 5003, 'numero' => 104, 'nombres' => 'Ana', 'apellido_paterno' => 'Pérez', 'estatus' => 'B'],
        // Liquidación anterior a su alta en Kron.
        ['id' => 5004, 'numero' => 105, 'nombres' => 'Pedro', 'apellido_paterno' => 'Pérez', 'estatus' => 'B', 'fecha_baja' => '2024-01-10', 'causa_baja' => '1'],
    ]));

    $revision = $this->getJson("{$this->base}/importaciones-microsip/{$id}")
        ->assertOk()
        ->assertJsonPath('data.resumen.bajas', 1)
        ->assertJsonPath('data.resumen.por_revisar', 3)
        ->assertJsonPath('data.bajas.0.empleado_id', $rosa->id)
        ->assertJsonPath('data.bajas.0.fecha_baja', '2026-02-15')
        ->assertJsonPath('data.bajas.0.causa', 'Separación voluntaria');
    $motivos = $revision->collect('data.por_revisar')->pluck('motivo', 'empleado_id');
    expect($motivos[$luis->id])->toContain('trabajó después')
        ->and($motivos[$ana->id])->toContain('sin nómina de liquidación')
        ->and($motivos[$pedro->id])->toContain('antes de su alta');

    $this->postJson("{$this->base}/importaciones-microsip/{$id}/aplicacion")->assertOk()->assertJsonPath('data.resumen.bajas', 1);

    expect($rosa->refresh())
        ->estaEnAlta()->toBeFalse()
        ->fecha_baja->toDateString()->toBe('2026-02-15')
        ->motivo_baja->toBe('Baja en Microsip (Separación voluntaria).')
        ->clave_externa->toBe('5001');
    expect($luis->refresh()->estaEnAlta())->toBeTrue()
        ->and($ana->refresh()->estaEnAlta())->toBeTrue()
        ->and($pedro->refresh()->estaEnAlta())->toBeTrue();
});
