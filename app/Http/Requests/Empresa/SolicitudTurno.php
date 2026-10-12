<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Turno con horario de los 7 días (1 = lunes … 7 = domingo) y pausas.
 */
class SolicitudTurno extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $creando = $this->isMethod('post');
        $hora = ['nullable', 'date_format:H:i'];

        return [
            'nombre' => [$creando ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('turnos')->where('empresa_id', $this->empresa()->id)->ignore($this->route('turno')?->id)],
            'clave' => ['nullable', 'string', 'max:20'],
            'tolerancia_entrada_minuto' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'tolerancia_salida_minuto' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'minimo_extra_minuto' => ['sometimes', 'integer', 'min:0', 'max:480'],
            'activo' => ['sometimes', 'boolean'],

            'dias' => [$creando ? 'required' : 'sometimes', 'array', 'size:7'],
            'dias.*.dia_semana' => ['required', 'integer', 'between:1,7', 'distinct'],
            'dias.*.es_laboral' => ['required', 'boolean'],
            'dias.*.hora_entrada' => ['required_if_accepted:dias.*.es_laboral', ...$hora],
            'dias.*.hora_salida' => ['required_if_accepted:dias.*.es_laboral', ...$hora],

            'pausas' => ['sometimes', 'array', 'max:6'],
            'pausas.*.nombre' => ['required', 'string', 'max:60'],
            'pausas.*.hora_inicio' => $hora,
            'pausas.*.duracion_minuto' => ['required', 'integer', 'min:1', 'max:240'],
            'pausas.*.es_pagada' => ['required', 'boolean'],
            'pausas.*.requiere_checada' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach ((array) $this->input('dias', []) as $i => $dia) {
                if (($dia['es_laboral'] ?? false) && ($dia['hora_entrada'] ?? null) === ($dia['hora_salida'] ?? null)) {
                    $validator->errors()->add("dias.{$i}.hora_salida", 'La salida debe ser distinta de la entrada.');
                }
            }

            if (! collect($this->input('dias', []))->contains(fn ($d) => $d['es_laboral'] ?? false) && $this->has('dias')) {
                $validator->errors()->add('dias', 'El turno debe tener al menos un día laboral.');
            }
        }];
    }

    public function attributes(): array
    {
        return [
            'dias.*.hora_entrada' => 'hora de entrada',
            'dias.*.hora_salida' => 'hora de salida',
            'tolerancia_entrada_minuto' => 'tolerancia de entrada',
            'tolerancia_salida_minuto' => 'tolerancia de salida',
            'minimo_extra_minuto' => 'mínimo para tiempo extra',
        ];
    }
}
