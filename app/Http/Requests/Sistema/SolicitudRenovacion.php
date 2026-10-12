<?php

namespace App\Http\Requests\Sistema;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SolicitudRenovacion extends FormRequest
{
    public function rules(): array
    {
        return [
            'plan_id' => ['required', Rule::exists('planes', 'id')->where('activo', true)],
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_vencimiento' => ['nullable', 'date', 'after_or_equal:fecha_inicio'],
            'dias_gracia' => ['nullable', 'integer', 'min:0', 'max:90'],
            'nota' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'plan_id' => 'plan',
            'fecha_inicio' => 'fecha de inicio',
            'fecha_vencimiento' => 'fecha de vencimiento',
            'dias_gracia' => 'días de gracia',
        ];
    }
}
