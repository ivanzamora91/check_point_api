<?php

namespace App\Http\Requests\Empresa;

use App\Models\PoliticaAsistencia;
use App\Models\VersionPolitica;
use Illuminate\Validation\Rule;

/**
 * Nueva excepción (con nivel y referencia) o nueva versión de una política existente.
 * Cada regla admite null = heredar del nivel superior.
 */
class SolicitudPolitica extends SolicitudEmpresaBase
{
    public function rules(): array
    {
        $creando = $this->routeIs('*.politicas.store');
        $booleano = ['nullable', 'boolean'];

        return [
            'nivel' => $creando
                ? ['required', Rule::in([PoliticaAsistencia::DEPARTAMENTO, PoliticaAsistencia::PUESTO, PoliticaAsistencia::EMPLEADO])]
                : ['prohibited'],
            'referencia_id' => $creando ? ['required', 'integer'] : ['prohibited'],

            'fecha_inicio_vigencia' => ['nullable', 'date'],
            'motivo' => ['nullable', 'string', 'max:255'],

            'permite_boton' => $booleano,
            'permite_gps' => $booleano,
            'permite_facial' => $booleano,
            'permite_facial_gps' => $booleano,
            'permite_kiosco' => $booleano,
            'requiere_prueba_vida' => $booleano,
            'permite_fuera_linea' => $booleano,
            'precision_maxima_metro' => ['nullable', 'integer', 'min:10', 'max:1000'],
            'restringe_ubicacion' => $booleano,
            'ubicacion_ids' => ['nullable', 'array'],
            'ubicacion_ids.*' => ['integer', $this->existeEnEmpresa('ubicaciones_laborales')],

            'modalidad_comida' => ['nullable', Rule::in(VersionPolitica::MODALIDADES_COMIDA)],
            'duracion_comida_minuto' => ['nullable', 'integer', 'min:0', 'max:240'],
            'tolerancia_comida_minuto' => ['nullable', 'integer', 'min:0', 'max:120'],
            'es_comida_pagada' => $booleano,
        ];
    }

    public function attributes(): array
    {
        return [
            'fecha_inicio_vigencia' => 'fecha de inicio',
            'precision_maxima_metro' => 'precisión máxima',
            'duracion_comida_minuto' => 'duración de la comida',
            'tolerancia_comida_minuto' => 'tolerancia de la comida',
            'ubicacion_ids' => 'ubicaciones',
        ];
    }
}
