<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Foundation\Http\FormRequest;

class SolicitudImportacion extends FormRequest
{
    public function rules(): array
    {
        return [
            'archivo' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
            'crear_catalogos' => ['sometimes', 'boolean'],
            'solo_validar' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['archivo' => 'archivo'];
    }
}
