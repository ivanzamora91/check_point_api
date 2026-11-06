<?php

namespace App\Http\Requests\Empresa;

use Illuminate\Validation\Rule;

/**
 * Divisiones, departamentos y puestos: nombre y clave únicos dentro de la empresa.
 */
class SolicitudCatalogo extends SolicitudEmpresaBase
{
    /** Tabla → nombre del parámetro de ruta. */
    private const PARAMETROS = ['divisiones' => 'division', 'departamentos' => 'departamento', 'puestos' => 'puesto'];

    /** divisiones | departamentos | puestos, según el nombre de la ruta (empresa.{tabla}.store|update). */
    private function tabla(): string
    {
        return explode('.', (string) $this->route()->getName())[1];
    }

    public function rules(): array
    {
        $tabla = $this->tabla();
        $registro = $this->route(self::PARAMETROS[$tabla]);
        $unico = fn (string $columna) => Rule::unique($tabla, $columna)
            ->where('empresa_id', $this->empresa()->id)
            ->ignore($registro?->id);

        $reglas = [
            'nombre' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:100', $unico('nombre')],
            'clave' => ['nullable', 'string', 'max:20', 'alpha_dash', $unico('clave')],
            'activo' => ['sometimes', 'boolean'],
        ];

        if ($tabla === 'departamentos') {
            $reglas['division_id'] = ['nullable', 'integer', $this->existeEnEmpresa('divisiones')];
            $reglas['jefe_empleado_id'] = ['nullable', 'integer', $this->existeEnEmpresa('empleados')->where('estatus', 'alta')];
        }

        return $reglas;
    }
}
