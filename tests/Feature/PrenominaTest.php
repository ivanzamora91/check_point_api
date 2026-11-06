<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Incidencia;
use App\Models\Jornada;
use App\Models\OrdenMicrosip;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\TipoPermiso;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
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

    $turno = $this->postJson("{$this->base}/turnos", [
        'nombre' => 'Oficina',
        'dias' => array_map(fn ($d) => [
            'dia_semana' => $d, 'es_laboral' => $d <= 5,
            'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null,
        ], range(1, 7)),
    ])->json('data.id');

    $alta = function (string $numero, string $nombre) use ($turno) {
        $id = $this->postJson("{$this->base}/empleados", [
            'numero_empleado' => $numero, 'nombre' => $nombre, 'apellido_paterno' => 'Paz', 'fecha_alta' => '2026-01-01',
            'departamento_id' => $this->departamento->id,
        ])->assertCreated()->json('data.id');
        $this->postJson("{$this->base}/empleados/{$id}/turnos", ['turno_id' => $turno, 'fecha_inicio' => '2026-03-02'])->assertSuccessful();

        return Empleado::find($id);
    };

    // Rosa ya se importó de Microsip (clave 5001); Luis todavía no.
    $this->rosa = $alta('8', 'Rosa');
    $this->rosa->update(['clave_externa' => '5001']);
    $this->luis = $alta('9', 'Luis');

    $checar = fn (Empleado $e, string $tipo, string $fechaHora) => $this->postJson("{$this->base}/eventos-asistencia", [
        'empleado_id' => $e->id, 'tipo' => $tipo, 'fecha_hora' => $fechaHora, 'motivo' => 'Prueba',
    ])->assertCreated();

    // Rosa: lunes llega una hora tarde y se queda dos horas; martes falta; miércoles y jueves vacaciones; viernes normal.
    $checar($this->rosa, 'entrada', '2026-03-02 09:00');
    $checar($this->rosa, 'salida', '2026-03-02 19:00');
    $checar($this->rosa, 'entrada', '2026-03-06 08:00');
    $checar($this->rosa, 'salida', '2026-03-06 17:00');

    $vacaciones = TipoPermiso::where('empresa_id', $this->empresa->id)->where('clave', 'VAC')->value('id')
        ?? $this->getJson("{$this->base}/tipos-permisos")->collect('data')->firstWhere('clave', 'VAC')['id'];
    $this->postJson("{$this->base}/permisos-laborales", [
        'empleado_id' => $this->rosa->id, 'tipo_permiso_id' => $vacaciones, 'fecha_inicio' => '2026-03-04', 'fecha_fin' => '2026-03-05',
    ])->assertCreated();

    foreach (['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06'] as $fecha) {
        $this->artisan('asistencia:calcular', ['--fecha' => $fecha])->assertSuccessful();
    }

    // Lo autorizado del extra del lunes (lo hace ServicioTiempoExtra al aprobar): 45 de los minutos calculados.
    Jornada::vigentes()->where('empleado_id', $this->rosa->id)->where('fecha', '2026-03-02')->update(['minuto_extra_autorizado' => 45]);

    // Luis falta toda la semana; la falta del lunes se justificó.
    $falta = Incidencia::where('empleado_id', $this->luis->id)->where('tipo', 'falta')->whereDate('fecha', '2026-03-02')->firstOrFail();
    $this->postJson("{$this->base}/incidencias/{$falta->id}/resolucion", ['estatus' => 'justificada', 'comentario' => 'Cita médica'])->assertOk();

    $this->periodo = 'fecha_inicial=2026-03-02&fecha_final=2026-03-08';
});

it('calcula por empleado faltas, retardos, extra autorizado y vacaciones del periodo', function () {
    // El retardo del lunes sigue abierto después de checar la salida (antes el recálculo lo descartaba).
    $retardo = Incidencia::where('empleado_id', $this->rosa->id)->where('tipo', 'retardo')->sole();
    expect($retardo)->estatus->toBe('abierta')->minuto->toBe(60);
    $retardo = $retardo->minuto;

    $prenomina = $this->getJson("{$this->base}/prenomina?{$this->periodo}")->assertOk();

    $rosa = $prenomina->collect('data.empleados')->firstWhere('empleado_id', $this->rosa->id);
    expect($rosa)
        ->clave_externa->toBe('5001')
        ->exportable->toBeTrue()
        ->faltas->toBe(['dias' => 1, 'minutos' => $retardo])
        ->horas_extra->toBe(['minutos' => 45, 'dias' => 1])
        ->vacaciones->toBe([['fecha_inicial' => '2026-03-04', 'fecha_final' => '2026-03-05', 'dias' => 2]])
        ->avisos->toBe(['2 incidencias sin atender.']); // el retardo y la falta siguen abiertos (sí descuentan)

    $luis = $prenomina->collect('data.empleados')->firstWhere('empleado_id', $this->luis->id);
    expect($luis)->exportable->toBeFalse()->faltas->toBe(['dias' => 4, 'minutos' => 0]);
    expect(collect($luis['avisos'])->implode(' '))->toContain('Sin clave de Microsip');

    $prenomina->assertJsonPath('data.resumen.exportables', 1)->assertJsonPath('data.resumen.no_exportables', 1);

    // Sin descontar retardos, sólo quedan las faltas de día completo.
    $sinRetardos = $this->getJson("{$this->base}/prenomina?{$this->periodo}&descontar_retardos=0")->collect('data.empleados')->firstWhere('empleado_id', $this->rosa->id);
    expect($sinRetardos['faltas'])->toBe(['dias' => 1, 'minutos' => 0]);
});

it('exporta sólo a quien tiene clave de Microsip, con lo que calcula Kron', function () {
    $alta = $this->postJson("{$this->base}/prenomina/exportacion?{$this->periodo}", [
        'fecha_inicial' => '2026-03-02', 'fecha_final' => '2026-03-08', 'nomina_id' => 2511015, 'simular' => true, 'capturas_manuales' => 'omitir',
    ])->assertCreated()->assertJsonPath('data.empleados', 1);

    $orden = OrdenMicrosip::findOrFail($alta->json('data.id'));
    expect($orden)->tipo->toBe('exportar')->nomina_microsip->toBe(2511015);
    expect($orden->contenido)
        ->simular->toBeTrue()
        ->capturas_manuales->toBe('omitir')
        ->septimo_con_vacaciones->toBe('completo');
    expect($orden->contenido['empleados'])->toHaveCount(1);
    expect($orden->contenido['empleados'][0])
        ->empleado_id->toBe(5001)
        ->horas_extra->toBe(['minutos' => 45, 'dias' => 1])
        ->vacaciones->toBe([['fecha_inicial' => '2026-03-04', 'fecha_final' => '2026-03-05', 'dias' => 2]]);

    // Sin nadie que exportar no se crea la orden (un lote vacío borraría lo exportado antes).
    $this->postJson("{$this->base}/prenomina/exportacion", [
        'fecha_inicial' => '2026-03-02', 'fecha_final' => '2026-03-08', 'nomina_id' => 2511015, 'excluir' => [$this->rosa->id],
    ])->assertStatus(422)->assertJsonPath('codigo', 'PRENOMINA_VACIA');
});

it('la prenómina abarca a toda la empresa', function () {
    $rh = Usuario::factory()->for($this->cuenta)->create();
    asignarRol($rh, 'recursos_humanos', $this->empresa);
    UsuarioAmbito::create(['usuario_id' => $rh->id, 'empresa_id' => $this->empresa->id, 'tipo' => UsuarioAmbito::DEPARTAMENTO, 'referencia_id' => $this->departamento->id]);
    Sanctum::actingAs($rh);

    $this->getJson("{$this->base}/prenomina?{$this->periodo}")->assertForbidden()->assertJsonPath('codigo', 'PRENOMINA_SIN_ALCANCE');
});
