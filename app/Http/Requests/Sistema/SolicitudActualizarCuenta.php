<?php

namespace App\Http\Requests\Sistema;

use App\Support\Reglas;
use Illuminate\Foundation\Http\FormRequest;

class SolicitudActualizarCuenta extends FormRequest
{
    public function rules(): array
    {
        return [
            'nombre' => ['sometimes', 'required', 'string', 'max:150'],
            'razon_social' => ['nullable', 'string', 'max:200'],
            'rfc' => ['nullable', 'string', Reglas::RFC],
            'correo_contacto' => ['nullable', 'email', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:20'],
        ];
    }

    public function attributes(): array
    {
        return ['rfc' => 'RFC', 'correo_contacto' => 'correo de contacto'];
    }
}
