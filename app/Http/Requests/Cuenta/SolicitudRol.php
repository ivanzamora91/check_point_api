<?php

namespace App\Http\Requests\Cuenta;

use App\Support\CatalogoPermisos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SolicitudRol extends FormRequest
{
    public function rules(): array
    {
        $creando = $this->isMethod('post');

        return [
            'nombre' => [$creando ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('roles', 'nombre')->where('cuenta_id', $this->user()->cuenta_id)->ignore($this->route('rol')?->id)],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'permisos' => [$creando ? 'required' : 'sometimes', 'array', 'min:1'],
            'permisos.*' => ['string', Rule::in(CatalogoPermisos::claves())],
        ];
    }

    public function messages(): array
    {
        return ['permisos.required' => 'Elija al menos un permiso.'];
    }
}
