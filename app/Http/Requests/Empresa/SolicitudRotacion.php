<?php

namespace App\Http\Requests\Empresa;

use App\Models\Rotacion;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SolicitudRotacion extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $creando = $this->isMethod('post');

        return [
            'nombre' => [$creando ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('rotaciones')->where('empresa_id', $this->empresa()->id)->ignore($this->route('rotacion')?->id)],
            'unidad' => [$creando ? 'required' : 'sometimes', Rule::in([Rotacion::POR_DIA, Rotacion::POR_SEMANA])],
            'activo' => ['sometimes', 'boolean'],
            // Cada paso: id de turno o null para descanso.
            'pasos' => [$creando ? 'required' : 'sometimes', 'array', 'min:2', 'max:60'],
            'pasos.*' => ['nullable', 'integer', $this->existeEnEmpresa('turnos')],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->has('pasos') && collect($this->input('pasos'))->filter()->isEmpty()) {
                $validator->errors()->add('pasos', 'La rotación debe incluir al menos un turno (no sólo descansos).');
            }
        }];
    }
}
