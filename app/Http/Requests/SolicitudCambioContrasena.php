<?php

namespace App\Http\Requests;

use App\Enums\TipoUsuario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class SolicitudCambioContrasena extends FormRequest
{
    public function rules(): array
    {
        // Los empleados usan contraseñas sencillas; los administradores, más robustas.
        $reglaContrasena = $this->user()->tipo === TipoUsuario::Empleado
            ? Password::min(6)->letters()->numbers()
            : Password::min(8)->mixedCase()->numbers();

        return [
            'contrasena_actual' => ['required', 'string'],
            'contrasena_nueva' => ['required', 'string', 'max:100', $reglaContrasena],
            'confirmacion_contrasena' => ['required', 'same:contrasena_nueva'],
        ];
    }

    public function attributes(): array
    {
        return [
            'contrasena_actual' => 'contraseña actual',
            'contrasena_nueva' => 'contraseña nueva',
            'confirmacion_contrasena' => 'confirmación de contraseña',
        ];
    }
}
