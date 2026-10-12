<?php

namespace App\Http\Requests\Empresa;

use App\Models\Empresa;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Base para solicitudes bajo /empresas/{empresa}: referencias siempre dentro de la misma empresa.
 */
abstract class SolicitudEmpresaBase extends FormRequest
{
    protected function empresa(): Empresa
    {
        return $this->route('empresa');
    }

    /** Registro existente, no eliminado, de esta empresa. */
    protected function existeEnEmpresa(string $tabla): Exists
    {
        return Rule::exists($tabla, 'id')
            ->where('empresa_id', $this->empresa()->id)
            ->whereNull('fecha_eliminacion');
    }

    /** Reglas de asignación (división, departamento, puesto, jefe), todas opcionales. */
    protected function reglasAsignacion(?int $empleadoExcluido = null): array
    {
        return [
            'division_id' => ['nullable', 'integer', $this->existeEnEmpresa('divisiones')],
            'departamento_id' => ['nullable', 'integer', $this->existeEnEmpresa('departamentos')],
            'puesto_id' => ['nullable', 'integer', $this->existeEnEmpresa('puestos')],
            'jefe_empleado_id' => array_filter([
                'nullable',
                'integer',
                $this->existeEnEmpresa('empleados')->where('estatus', 'alta'),
                $empleadoExcluido ? Rule::notIn([$empleadoExcluido]) : null,
            ]),
        ];
    }

    public function attributes(): array
    {
        return [
            'division_id' => 'división',
            'departamento_id' => 'departamento',
            'puesto_id' => 'puesto',
            'jefe_empleado_id' => 'jefe',
            'numero_empleado' => 'número de empleado',
            'apellido_paterno' => 'apellido paterno',
            'apellido_materno' => 'apellido materno',
            'curp' => 'CURP',
            'rfc' => 'RFC',
            'nss' => 'NSS',
            'fecha_alta' => 'fecha de alta',
            'fecha_inicio' => 'fecha de inicio',
        ];
    }
}
