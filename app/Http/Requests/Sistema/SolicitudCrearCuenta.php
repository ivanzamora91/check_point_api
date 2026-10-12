<?php

namespace App\Http\Requests\Sistema;

use App\Support\Reglas;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SolicitudCrearCuenta extends FormRequest
{
    public function rules(): array
    {
        return [
            'cuenta.nombre' => ['required', 'string', 'max:150'],
            'cuenta.razon_social' => ['nullable', 'string', 'max:200'],
            'cuenta.rfc' => ['nullable', 'string', Reglas::RFC],
            'cuenta.correo_contacto' => ['nullable', 'email', 'max:150'],
            'cuenta.telefono' => ['nullable', 'string', 'max:20'],

            'administrador.nombre' => ['required', 'string', 'max:150'],
            'administrador.correo' => ['required', 'email', 'max:150', Rule::unique('usuarios', 'correo')],

            'suscripcion.plan_id' => ['required', Rule::exists('planes', 'id')->where('activo', true)],
            'suscripcion.fecha_inicio' => ['nullable', 'date'],
            'suscripcion.fecha_vencimiento' => ['nullable', 'date', 'after_or_equal:suscripcion.fecha_inicio'],
            'suscripcion.dias_gracia' => ['nullable', 'integer', 'min:0', 'max:90'],
            'suscripcion.nota' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'cuenta.nombre' => 'nombre de la cuenta',
            'cuenta.rfc' => 'RFC',
            'cuenta.correo_contacto' => 'correo de contacto',
            'administrador.nombre' => 'nombre del administrador',
            'administrador.correo' => 'correo del administrador',
            'suscripcion.plan_id' => 'plan',
            'suscripcion.fecha_inicio' => 'fecha de inicio',
            'suscripcion.fecha_vencimiento' => 'fecha de vencimiento',
            'suscripcion.dias_gracia' => 'días de gracia',
        ];
    }
}
