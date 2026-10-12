<?php

namespace App\Http\Requests\Sistema;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Suspender o cancelar exige motivo (queda en auditoría); reactivar lo admite opcional.
 */
class SolicitudMotivo extends FormRequest
{
    public function rules(): array
    {
        $requerido = $this->routeIs('*.reactivacion') ? 'nullable' : 'required';

        return [
            'motivo' => [$requerido, 'string', 'max:255'],
        ];
    }
}
