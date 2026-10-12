<?php

namespace App\Http\Resources;

use App\Models\PoliticaAsistencia;
use App\Models\VersionPolitica;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Política de un nivel con su versión vigente hoy, la programada (si hay) y el historial.
 *
 * @mixin PoliticaAsistencia
 */
class PoliticaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $hoy = CarbonImmutable::now($this->empresa->zona_horaria)->toDateString();
        $versiones = $this->versiones->sortByDesc('fecha_inicio_vigencia')->values();

        $vigente = $versiones->first(fn ($v) => $v->fecha_inicio_vigencia->toDateString() <= $hoy
            && ($v->fecha_fin_vigencia === null || $v->fecha_fin_vigencia->toDateString() >= $hoy));

        return [
            'id' => $this->id,
            'nivel' => $this->nivel,
            'referencia_id' => $this->referencia_id,
            // Nombre del departamento, puesto o empleado (lo calcula el controlador).
            'referencia' => $this->getAttribute('referencia_nombre'),
            'vigente' => $vigente ? self::version($vigente) : null,
            'programada' => ($programada = $versiones->first(fn ($v) => $v->fecha_inicio_vigencia->toDateString() > $hoy))
                ? self::version($programada)
                : null,
            'historial' => $versiones->map(fn ($v) => self::version($v)),
        ];
    }

    public static function version(VersionPolitica $version): array
    {
        return [
            'id' => $version->id,
            'version' => $version->version,
            'fecha_inicio_vigencia' => $version->fecha_inicio_vigencia->toDateString(),
            'fecha_fin_vigencia' => $version->fecha_fin_vigencia?->toDateString(),
            ...$version->only(VersionPolitica::CAMPOS_REGLA),
            'ubicacion_ids' => $version->ubicaciones->pluck('id')->values(),
            'motivo' => $version->motivo,
            'creado_por' => $version->creador?->nombre,
        ];
    }
}
