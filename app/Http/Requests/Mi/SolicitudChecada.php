<?php

namespace App\Http\Requests\Mi;

use App\Models\EventoAsistencia;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Una checada (POST mi/checadas) o un lote de checadas guardadas sin conexión (POST mi/checadas/sincronizacion).
 */
class SolicitudChecada extends FormRequest
{
    /** Máximo de checadas por sincronización. */
    public const MAXIMO_LOTE = 50;

    public function rules(): array
    {
        if (! $this->routeIs('mi.checadas.sincronizacion')) {
            return $this->reglasChecada('');
        }

        return [
            'checadas' => ['required', 'array', 'min:1', 'max:'.self::MAXIMO_LOTE],
            ...$this->reglasChecada('checadas.*.'),
        ];
    }

    private function reglasChecada(string $prefijo): array
    {
        return [
            "{$prefijo}clave_idempotencia" => ['required', 'uuid', ...($prefijo ? ['distinct'] : [])],
            // El reconocimiento facial necesita conexión: no se acepta en lo sincronizado después.
            "{$prefijo}metodo" => ['required', Rule::in($prefijo ? ['boton', 'gps'] : ['boton', 'gps', 'facial', 'facial_gps'])],
            "{$prefijo}tipo" => ['nullable', Rule::in(EventoAsistencia::TIPOS)],
            "{$prefijo}es_fuera_linea" => [$prefijo ? 'accepted' : 'sometimes', 'boolean'],
            "{$prefijo}fecha_hora_dispositivo" => [$prefijo ? 'required' : 'nullable', 'date'],
            "{$prefijo}latitud" => ['nullable', 'numeric', 'between:-90,90', "required_with:{$prefijo}longitud"],
            "{$prefijo}longitud" => ['nullable', 'numeric', 'between:-180,180', "required_with:{$prefijo}latitud"],
            "{$prefijo}precision_metro" => ['nullable', 'numeric', 'min:0'],
            "{$prefijo}identificador_dispositivo" => ['nullable', 'string', 'max:100'],
            ...($prefijo ? [] : [
                // Desde dónde checó el propio empleado (la app o el portal web); informativo.
                'origen' => ['nullable', Rule::in([EventoAsistencia::ORIGEN_MOVIL, EventoAsistencia::ORIGEN_WEB])],
                'fotos' => ['required_if:metodo,facial,facial_gps', 'array', 'max:'.config('facial.capturas_maximas')],
                'fotos.*' => ['image', 'mimes:jpeg,png', 'max:4096'],
            ]),
        ];
    }

    public function attributes(): array
    {
        return [
            'clave_idempotencia' => 'clave de la checada',
            'fecha_hora_dispositivo' => 'hora del dispositivo',
            'precision_metro' => 'precisión',
        ];
    }
}
