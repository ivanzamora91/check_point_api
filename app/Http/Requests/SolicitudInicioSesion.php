<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SolicitudInicioSesion extends FormRequest
{
    public function rules(): array
    {
        return [
            'usuario' => ['required', 'string', 'max:150'],
            'contrasena' => ['required', 'string', 'max:255'],
            'dispositivo' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function attributes(): array
    {
        return [
            'usuario' => 'usuario',
            'contrasena' => 'contraseña',
        ];
    }
}
