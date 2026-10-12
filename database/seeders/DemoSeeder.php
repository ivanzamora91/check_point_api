<?php

namespace Database\Seeders;

use App\Enums\EstatusCuenta;
use App\Enums\TipoUsuario;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Rol;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Illuminate\Database\Seeder;

/**
 * Datos de demostración para desarrollo local: un grupo con dos empresas y un usuario por tipo.
 * Todos los usuarios usan la contraseña definida en DEMO_CONTRASENA (.env).
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoSeeder no se ejecuta en producción.');

            return;
        }

        $contrasena = config('checkpoint.demo_contrasena');

        if (! $contrasena) {
            $this->command?->error('Defina DEMO_CONTRASENA en .env para crear los usuarios de demostración.');

            return;
        }

        $plan = Plan::firstOrCreate(['nombre' => 'Grupo'], [
            'descripcion' => 'Hasta 5 empresas y 500 empleados',
            'limite_empresa' => 5,
            'limite_empleado' => 500,
            'incluye_facial' => true,
            'incluye_kiosco' => true,
        ]);

        $cuenta = Cuenta::firstOrCreate(['nombre' => 'Grupo Demo'], [
            'razon_social' => 'Grupo Demo S.A. de C.V.',
            'correo_contacto' => 'contacto@demo.test',
            'estatus' => EstatusCuenta::Activa,
        ]);

        $cuenta->suscripciones()->firstOrCreate([], [
            'plan_id' => $plan->id,
            'fecha_inicio' => now()->subMonths(2)->toDateString(),
            'fecha_vencimiento' => now()->addMonths(10)->toDateString(),
            'dias_gracia' => 15,
            'estatus' => Suscripcion::ACTIVA,
            'nota' => 'Suscripción de demostración',
        ]);

        $norte = Empresa::firstOrCreate(['clave' => 'DEMN'], ['cuenta_id' => $cuenta->id, 'nombre' => 'Demo Norte']);
        $sur = Empresa::firstOrCreate(['clave' => 'DEMS'], ['cuenta_id' => $cuenta->id, 'nombre' => 'Demo Sur']);

        $this->usuario('cuenta@demo.test', 'Administrador de cuenta', TipoUsuario::Cuenta, $cuenta, $contrasena);

        $rh = $this->usuario('rh@demo.test', 'Recursos humanos Norte', TipoUsuario::Operativo, $cuenta, $contrasena);
        $rh->empresas()->syncWithoutDetaching([$norte->id]);
        $this->asignarRol($rh, 'recursos_humanos', $norte);

        $empleado = Usuario::firstOrCreate(['codigo_acceso' => 'DEMN0001'], [
            'cuenta_id' => $cuenta->id,
            'nombre' => 'Empleado Demo',
            'contrasena' => $contrasena,
            'tipo' => TipoUsuario::Empleado,
        ]);
        $empleado->empresas()->syncWithoutDetaching([$norte->id]);
        $this->asignarRol($empleado, 'empleado', $norte);

        $this->command?->info("Demo lista: cuenta \"{$cuenta->nombre}\" con empresas {$norte->clave} y {$sur->clave}.");
    }

    private function usuario(string $correo, string $nombre, TipoUsuario $tipo, Cuenta $cuenta, string $contrasena): Usuario
    {
        return Usuario::firstOrCreate(['correo' => $correo], [
            'cuenta_id' => $cuenta->id,
            'nombre' => $nombre,
            'contrasena' => $contrasena,
            'tipo' => $tipo,
        ]);
    }

    private function asignarRol(Usuario $usuario, string $claveRol, Empresa $empresa): void
    {
        $rol = Rol::whereNull('cuenta_id')->where('clave', $claveRol)->firstOrFail();

        $usuario->roles()->wherePivot('empresa_id', $empresa->id)->syncWithoutDetaching([
            $rol->id => ['empresa_id' => $empresa->id],
        ]);
    }
}
