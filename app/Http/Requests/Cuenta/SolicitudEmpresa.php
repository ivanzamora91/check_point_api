<?php

namespace App\Http\Requests\Cuenta;

use App\Support\Reglas;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SolicitudEmpresa extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('clave')) {
            $this->merge(['clave' => strtoupper(trim((string) $this->input('clave')))]);
        }
    }

    public function rules(): array
    {
        $creando = $this->isMethod('post');

        return [
            // La clave forma parte del código de acceso de los empleados: no se puede cambiar después.
            'clave' => $creando
                ? ['required', 'string', Reglas::CLAVE_EMPRESA, Rule::unique('empresas', 'clave')]
                : ['prohibited'],
            'nombre' => [$creando ? 'required' : 'sometimes', 'string', 'max:150'],
            'razon_social' => ['nullable', 'string', 'max:200'],
            'rfc' => ['nullable', 'string', Reglas::RFC],
            'zona_horaria' => ['sometimes', 'string', Rule::in(DateTimeZone::listIdentifiers(DateTimeZone::AMERICA))],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['rfc' => 'RFC', 'zona_horaria' => 'zona horaria'];
    }

    public function messages(): array
    {
        return [
            'clave.regex' => 'La clave debe tener de 3 a 6 letras o números, sin espacios.',
            'clave.prohibited' => 'La clave de la empresa no se puede cambiar porque forma parte de los códigos de acceso.',
        ];
    }
}
