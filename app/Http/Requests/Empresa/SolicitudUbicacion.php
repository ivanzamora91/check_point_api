<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Validation\Rule;

class SolicitudUbicacion extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $requerido = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'nombre' => [$requerido, 'string', 'max:100',
                Rule::unique('ubicaciones_laborales')->where('empresa_id', $this->empresa()->id)->ignore($this->route('ubicacion')?->id)],
            'direccion' => ['nullable', 'string', 'max:255'],
            'latitud' => [$requerido, 'numeric', 'between:-90,90'],
            'longitud' => [$requerido, 'numeric', 'between:-180,180'],
            'radio_metro' => [$requerido, 'integer', 'min:20', 'max:5000'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['radio_metro' => 'radio', 'direccion' => 'dirección'];
    }
}
