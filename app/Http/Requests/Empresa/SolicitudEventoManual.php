<?php

namespace App\Http\Requests\Empresa;

use App\Models\EventoAsistencia;
use Illuminate\Validation\Rule;

/** Checada capturada a mano (hora local de la empresa); puede reemplazar otra del mismo empleado. */
class SolicitudEventoManual extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        return [
            'empleado_id' => ['required', 'integer', $this->existeEnEmpresa('empleados')],
            'tipo' => ['required', Rule::in(EventoAsistencia::TIPOS)],
            'fecha_hora' => ['required', 'date_format:Y-m-d H:i'],
            'motivo' => ['required', 'string', 'max:255'],
            'reemplaza_id' => ['nullable', 'integer', Rule::exists('eventos_asistencia', 'id')
                ->where('empresa_id', $this->empresa()->id)
                ->where('empleado_id', $this->integer('empleado_id'))],
        ];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'empleado_id' => 'empleado', 'fecha_hora' => 'fecha y hora', 'reemplaza_id' => 'checada a reemplazar'];
    }
}
