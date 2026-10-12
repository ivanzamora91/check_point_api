<?php

use App\Models\Cuenta;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Jornada;
use App\Models\Kiosco;
use App\Models\PerfilFacial;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Servicios\Facial\ProveedorFacial;
use App\Servicios\ServicioReconocimientoFacial;
use App\Servicios\ServicioReportes;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Database\Seeders\PermisosSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ProveedorFacialFalso;

/*
 * Prueba de carga (no corre con la suite normal): php artisan test --group=carga
 * Una empresa con EMPLEADOS empleados y un mes de checadas; mide los procesos pesados.
 * Los límites son holgados: sirven para detectar retrocesos; los tiempos se imprimen al final.
 */
const EMPLEADOS = 500;

it('soporta una empresa mediana con un mes de checadas', function () {
    $this->app->instance(ProveedorFacial::class, new ProveedorFacialFalso);
    $this->seed(PermisosSeeder::class);
    $this->travelTo('2026-02-01 12:00:00');

    $cuenta = Cuenta::factory()->create();
    Suscripcion::factory()->for($cuenta)->for(Plan::factory()->create(['limite_empleado' => 5000]))->create();
    $empresa = Empresa::factory()->for($cuenta)->create(['zona_horaria' => 'America/Mexico_City']);
    $departamento = Departamento::factory()->for($empresa)->create();
    $admin = Usuario::factory()->for($cuenta)->administradorCuenta()->create();
    Sanctum::actingAs($admin);
    $base = "/api/v1/empresas/{$empresa->id}";

    $turno = $this->postJson("{$base}/turnos", [
        'nombre' => 'Oficina',
        'dias' => array_map(fn ($d) => ['dia_semana' => $d, 'es_laboral' => $d <= 5, 'hora_entrada' => $d <= 5 ? '08:00' : null, 'hora_salida' => $d <= 5 ? '17:00' : null], range(1, 7)),
    ])->json('data.id');

    // ── Volumen: empleados, asignaciones y checadas en bloque ─────────────
    $ahora = now();
    DB::table('empleados')->insert(array_map(fn ($i) => [
        'empresa_id' => $empresa->id, 'numero_empleado' => (string) $i, 'nombre' => "Empleado {$i}", 'apellido_paterno' => 'Carga',
        'estatus' => 'alta', 'fecha_alta' => '2026-01-01', 'fecha_creacion' => $ahora, 'fecha_actualizacion' => $ahora,
    ], range(1, EMPLEADOS)));
    $ids = Empleado::where('empresa_id', $empresa->id)->orderBy('id')->pluck('id');

    DB::table('asignaciones_laborales')->insert($ids->map(fn ($id) => [
        'empleado_id' => $id, 'empresa_id' => $empresa->id, 'departamento_id' => $departamento->id, 'fecha_inicio' => '2026-01-01',
        'fecha_creacion' => $ahora, 'fecha_actualizacion' => $ahora,
    ])->all());
    DB::table('asignaciones_turnos')->insert($ids->map(fn ($id) => [
        'empleado_id' => $id, 'turno_id' => $turno, 'posicion_inicial' => 0, 'fecha_inicio' => '2026-01-01',
        'fecha_creacion' => $ahora, 'fecha_actualizacion' => $ahora,
    ])->all());

    $eventos = [];
    foreach (CarbonPeriodImmutable::create('2026-02-02', '2026-02-27') as $dia) {
        if ($dia->isWeekend()) {
            continue;
        }
        foreach ($ids as $n => $id) {
            if (($n + $dia->day) % 23 === 0) {
                continue; // alguna falta
            }
            foreach (['entrada' => '08:00', 'salida' => '17:00'] as $tipo => $hora) {
                $momento = CarbonImmutable::parse("{$dia->toDateString()} {$hora}", 'America/Mexico_City')->addMinutes(($n * 7 + $dia->day) % 25 - 8)->utc();
                $eventos[] = [
                    'empresa_id' => $empresa->id, 'empleado_id' => $id, 'tipo' => $tipo, 'metodo' => 'gps', 'origen' => 'movil',
                    'fecha_hora_evento' => $momento, 'fecha_hora_recepcion' => $momento, 'es_fuera_linea' => false, 'estatus' => 'aceptado',
                    'clave_idempotencia' => (string) Str::uuid(), 'fecha_creacion' => $ahora, 'fecha_actualizacion' => $ahora,
                ];
            }
        }
    }
    foreach (array_chunk($eventos, 2000) as $bloque) {
        DB::table('eventos_asistencia')->insert($bloque);
    }

    $this->travelTo('2026-03-02 12:00:00');
    $tiempos = [];
    $medir = function (string $nombre, callable $proceso, float $limite) use (&$tiempos) {
        $inicio = hrtime(true);
        $proceso();
        $segundos = (hrtime(true) - $inicio) / 1e9;
        $tiempos[$nombre] = $segundos;
        expect($segundos)->toBeLessThan($limite, "{$nombre} tardó {$segundos} s");
    };

    // ── Mediciones ──────────────────────────────────────────────────────
    $medir('Cálculo nocturno de un día ('.EMPLEADOS.' empleados)', fn () => Artisan::call('asistencia:calcular', ['--fecha' => '2026-02-27']), 60);

    $medir('Recálculo del mes ('.EMPLEADOS.' × 28 días)', fn () => $this->postJson("{$base}/calculos", [
        'desde' => '2026-02-01', 'hasta' => '2026-02-28', 'motivo' => 'Carga',
    ])->assertStatus(202), 900);
    expect(Jornada::where('empresa_id', $empresa->id)->vigentes()->count())->toBe(EMPLEADOS * 28);

    $medir('Reporte concentrado del mes', fn () => $this->getJson("{$base}/reportes/concentrado?desde=2026-02-01&hasta=2026-02-28")
        ->assertOk()->assertJsonCount(EMPLEADOS, 'filas'), 30);
    $medir('Asistencia diaria del mes: sólo armar las filas', function () use ($empresa) {
        $reportes = app(ServicioReportes::class);
        $reporte = $reportes->reporte('asistencia-diaria');
        $contexto = $reportes->contexto($reporte, collect([$empresa]), $empresa->empleados()->getQuery(), ['desde' => '2026-02-01', 'hasta' => '2026-02-28']);
        expect($reportes->generar($reporte, $contexto, 50000)['filas'])->toHaveCount(EMPLEADOS * 28);
    }, 120);
    $medir('Asistencia diaria del mes a Excel ('.(EMPLEADOS * 28).' filas)', fn () => $this->get("{$base}/reportes/asistencia-diaria/excel?desde=2026-02-01&hasta=2026-02-28")
        ->assertOk(), 120);
    $medir('Tablero de la empresa', fn () => $this->getJson("{$base}/tablero")->assertOk(), 10);
    $medir('Listado de jornadas de un día', fn () => $this->getJson("{$base}/jornadas?desde=2026-02-27&hasta=2026-02-27")->assertOk(), 10);

    // Kiosco 1:N contra todos los rostros de la empresa (descifrar + comparar).
    $ids->each(function ($id, $n) use ($empresa, $admin) {
        $plantilla = array_fill(0, 128, 0.0);
        $plantilla[$n % 128] = 1.0;
        PerfilFacial::create([
            'empresa_id' => $empresa->id, 'empleado_id' => $id, 'plantilla' => [$plantilla, $plantilla, $plantilla], 'muestra' => 3, 'calidad' => 0.9,
            'version_modelo' => 'carga', 'estatus' => 'activo', 'version_aviso' => 'carga', 'fecha_consentimiento' => now(), 'registrado_por' => $admin->id,
        ]);
    });
    $kiosco = Kiosco::create(['empresa_id' => $empresa->id, 'nombre' => 'Carga', 'registrado_por' => $admin->id]);
    $foto = UploadedFile::fake()->image('r.jpg', 300, 500)->get();
    $medir('Identificación en kiosco contra '.EMPLEADOS.' rostros', fn () => app(ServicioReconocimientoFacial::class)->identificar($kiosco, [$foto]), 10);

    fwrite(STDERR, "\n".collect($tiempos)->map(fn ($s, $n) => sprintf('  %-55s %7.2f s', $n, $s))->implode("\n")."\n");
})->group('carga');
