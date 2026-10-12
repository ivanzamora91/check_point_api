<?php

namespace App\Http\Requests\Empresa;

use App\Support\Reglas;
use Illuminate\Validation\Rule;

class SolicitudEmpleado extends SolicitudEmpresaBase
{
    protected function prepareForValidation(): void
    {
        $mayusculas = [];

        foreach (['numero_empleado', 'curp', 'rfc'] as $campo) {
            if (is_string($this->input($campo))) {
                $mayusculas[$campo] = strtoupper(trim($this->input($campo)));
            }
        }

        if (is_string($this->input('correo'))) {
            $mayusculas['correo'] = strtolower(trim($this->input('correo')));
        }

        $this->merge($mayusculas);
    }

    public function rules(): array
    {
        $creando = $this->isMethod('post');
        $empleado = $this->route('empleado');
        $requerido = $creando ? 'required' : 'sometimes';

        $reglas = [
            // El número forma parte del código de acceso: se captura al alta y no se cambia.
            'numero_empleado' => $creando
                ? ['required', 'string', Reglas::NUMERO_EMPLEADO, Rule::unique('empleados')->where('empresa_id', $this->empresa()->id)]
                : ['prohibited'],
            'nombre' => [$requerido, 'string', 'max:100'],
            'apellido_paterno' => [$requerido, 'string', 'max:100'],
            'apellido_materno' => ['nullable', 'string', 'max:100'],
            'curp' => ['nullable', 'string', Reglas::CURP, Rule::unique('empleados')->where('empresa_id', $this->empresa()->id)->ignore($empleado?->id)],
            'rfc' => ['nullable', 'string', 'regex:/^[A-ZÑ&]{4}\d{6}[A-Z0-9]{3}$/iu'],
            'nss' => ['nullable', 'string', Reglas::NSS],
            'correo' => ['nullable', 'email', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:20'],
            // La fecha de alta sólo cambia con un reingreso.
            'fecha_alta' => $creando ? ['required', 'date'] : ['prohibited'],
        ];

        return $creando ? [...$reglas, ...$this->reglasAsignacion()] : $reglas;
    }

    public function messages(): array
    {
        return [
            'numero_empleado.unique' => 'Ya existe un empleado con ese número en la empresa (incluidas bajas).',
            'numero_empleado.regex' => 'El número de empleado sólo admite letras y números (máximo 15).',
            'numero_empleado.prohibited' => 'El número de empleado no se puede cambiar porque forma parte de su código de acceso.',
            'fecha_alta.prohibited' => 'La fecha de alta sólo cambia con un reingreso.',
        ];
    }
}
