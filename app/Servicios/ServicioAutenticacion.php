<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Usuario;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ServicioAutenticacion
{
    public const INTENTOS_MAXIMOS = 5;

    public const MINUTOS_BLOQUEO = 15;

    public function __construct(private readonly ServicioAuditoria $auditoria) {}

    /**
     * Valida credenciales (correo o código de acceso) y emite un token de Sanctum.
     *
     * @return array{token: string, usuario: Usuario}
     */
    public function iniciarSesion(string $identificador, string $contrasena, ?string $dispositivo): array
    {
        $usuario = $this->buscarUsuario($identificador);

        if ($usuario === null) {
            $this->auditoria->registrar('inicio_sesion_fallido', valorNuevo: ['usuario' => $identificador]);

            throw $this->credencialesInvalidas();
        }

        if ($usuario->estaBloqueado()) {
            throw new ErrorNegocio(
                'USUARIO_BLOQUEADO',
                'Usuario bloqueado temporalmente por intentos fallidos. Intente más tarde.',
                423,
                ['bloqueado_hasta' => $usuario->bloqueado_hasta->toIso8601String()],
            );
        }

        if (! Hash::check($contrasena, $usuario->contrasena)) {
            $this->registrarIntentoFallido($usuario);

            throw $this->credencialesInvalidas();
        }

        if (! $usuario->activo) {
            throw new ErrorNegocio('USUARIO_INACTIVO', 'El usuario está desactivado.', 403);
        }

        // El administrador de cuenta sí puede entrar con la cuenta suspendida para ver su estado.
        if (! $usuario->esAdministradorSistema()
            && ! $usuario->esAdministradorCuenta()
            && ! $usuario->cuenta?->permiteOperar()) {
            throw new ErrorNegocio('CUENTA_SUSPENDIDA', 'La cuenta no está vigente. Contacte al administrador de su cuenta.', 423);
        }

        $usuario->forceFill([
            'intento_fallido' => 0,
            'bloqueado_hasta' => null,
            'ultimo_acceso' => now(),
        ])->save();

        $token = $usuario->createToken(Str::limit($dispositivo ?: 'api', 100, ''))->plainTextToken;

        $this->auditoria->registrar('inicio_sesion', $usuario, usuario: $usuario);

        return ['token' => $token, 'usuario' => $usuario];
    }

    public function cerrarSesion(Usuario $usuario): void
    {
        $usuario->currentAccessToken()?->delete();

        $this->auditoria->registrar('cierre_sesion', $usuario, usuario: $usuario);
    }

    /**
     * Cambia la contraseña y revoca los demás tokens del usuario (conserva la sesión actual).
     */
    public function cambiarContrasena(Usuario $usuario, string $actual, string $nueva): void
    {
        if (! Hash::check($actual, $usuario->contrasena)) {
            throw new ErrorNegocio('CONTRASENA_ACTUAL_INCORRECTA', 'La contraseña actual es incorrecta.', 422);
        }

        if (Hash::check($nueva, $usuario->contrasena)) {
            throw new ErrorNegocio('CONTRASENA_REPETIDA', 'La nueva contraseña debe ser distinta a la actual.', 422);
        }

        $usuario->forceFill([
            'contrasena' => $nueva,
            'debe_cambiar_contrasena' => false,
        ])->save();

        $tokenActual = $usuario->currentAccessToken();

        $usuario->tokens()
            ->when($tokenActual?->getKey(), fn ($q, $id) => $q->whereKeyNot($id))
            ->delete();

        $this->auditoria->registrar('cambio_contrasena', $usuario, usuario: $usuario);
    }

    private function buscarUsuario(string $identificador): ?Usuario
    {
        $identificador = trim($identificador);

        return str_contains($identificador, '@')
            ? Usuario::where('correo', Str::lower($identificador))->first()
            : Usuario::where('codigo_acceso', Str::upper($identificador))->first();
    }

    private function registrarIntentoFallido(Usuario $usuario): void
    {
        $intentos = $usuario->intento_fallido + 1;

        if ($intentos >= self::INTENTOS_MAXIMOS) {
            $usuario->forceFill(['intento_fallido' => 0, 'bloqueado_hasta' => now()->addMinutes(self::MINUTOS_BLOQUEO)])->save();
            $this->auditoria->registrar('usuario_bloqueado', $usuario, usuario: $usuario);

            return;
        }

        $usuario->forceFill(['intento_fallido' => $intentos])->save();
        $this->auditoria->registrar('inicio_sesion_fallido', $usuario, usuario: $usuario);
    }

    private function credencialesInvalidas(): ErrorNegocio
    {
        return new ErrorNegocio('CREDENCIALES_INVALIDAS', 'Usuario o contraseña incorrectos.', 422);
    }
}
