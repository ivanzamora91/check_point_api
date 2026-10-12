<?php

namespace App\Servicios;

use App\Enums\TipoUsuario;
use App\Models\Cuenta;
use App\Models\Usuario;
use App\Models\UsuarioAmbito;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Usuarios administrativos que crea el administrador de cuenta (RH, supervisores, autorizadores…)
 * y sus accesos: empresas, roles por empresa y ámbito (divisiones/departamentos).
 */
class ServicioUsuariosCuenta
{
    public function __construct(
        private readonly GeneradorContrasena $generador,
        private readonly ServicioAuditoria $auditoria,
    ) {}

    /**
     * @param  list<array{empresa_id: int, rol_ids?: list<int>, division_ids?: list<int>, departamento_ids?: list<int>}>  $accesos
     * @return array{usuario: Usuario, contrasena: string}
     */
    public function crear(Cuenta $cuenta, array $datos, array $accesos): array
    {
        return DB::transaction(function () use ($cuenta, $datos, $accesos) {
            $contrasena = $this->generador->temporal();

            $usuario = Usuario::create([
                'cuenta_id' => $cuenta->id,
                'nombre' => $datos['nombre'],
                'correo' => Str::lower($datos['correo']),
                'contrasena' => $contrasena,
                'tipo' => TipoUsuario::Operativo,
                'debe_cambiar_contrasena' => true,
            ]);

            $this->sincronizarAccesos($usuario, $accesos);

            return ['usuario' => $usuario, 'contrasena' => $contrasena];
        });
    }

    public function actualizar(Usuario $usuario, array $datos, ?array $accesos): Usuario
    {
        return DB::transaction(function () use ($usuario, $datos, $accesos) {
            $usuario->update($datos);

            if (isset($datos['activo']) && ! $datos['activo']) {
                $usuario->tokens()->delete();
            }

            if ($accesos !== null) {
                $this->sincronizarAccesos($usuario, $accesos);
            }

            return $usuario;
        });
    }

    /** Reemplaza empresas, roles y ámbitos del usuario por los indicados. */
    public function sincronizarAccesos(Usuario $usuario, array $accesos): void
    {
        $usuario->empresas()->sync(array_column($accesos, 'empresa_id'));

        DB::table('usuarios_roles')->where('usuario_id', $usuario->id)->delete();
        $usuario->ambitos()->delete();

        foreach ($accesos as $acceso) {
            foreach (array_unique($acceso['rol_ids'] ?? []) as $rolId) {
                $usuario->roles()->attach($rolId, ['empresa_id' => $acceso['empresa_id']]);
            }

            foreach ([UsuarioAmbito::DIVISION => 'division_ids', UsuarioAmbito::DEPARTAMENTO => 'departamento_ids'] as $tipo => $campo) {
                foreach (array_unique($acceso[$campo] ?? []) as $referencia) {
                    $usuario->ambitos()->create(['empresa_id' => $acceso['empresa_id'], 'tipo' => $tipo, 'referencia_id' => $referencia]);
                }
            }
        }

        $this->auditoria->registrar('actualizar_accesos', $usuario, valorNuevo: ['accesos' => $accesos]);
    }

    public function restablecerContrasena(Usuario $usuario): string
    {
        $contrasena = $this->generador->temporal();

        $usuario->forceFill([
            'contrasena' => $contrasena,
            'debe_cambiar_contrasena' => true,
            'intento_fallido' => 0,
            'bloqueado_hasta' => null,
        ])->save();

        $usuario->tokens()->delete();
        $this->auditoria->registrar('restablecer_contrasena', $usuario);

        return $contrasena;
    }
}
