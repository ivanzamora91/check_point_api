<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class UbicacionLaboral extends ModeloBase
{
    use Auditable, EliminacionLogica, HasFactory;

    protected $table = 'ubicaciones_laborales';

    protected $fillable = ['empresa_id', 'nombre', 'direccion', 'latitud', 'longitud', 'radio_metro', 'activo'];

    protected $attributes = ['activo' => true, 'radio_metro' => 150];

    protected function casts(): array
    {
        return [
            'latitud' => 'float',
            'longitud' => 'float',
            'radio_metro' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function versionesPoliticas(): BelongsToMany
    {
        return $this->belongsToMany(VersionPolitica::class, 'versiones_politicas_ubicaciones', 'ubicacion_laboral_id', 'version_politica_id');
    }

    /** Distancia en metros a un punto (fórmula de Haversine). */
    public function distanciaA(float $latitud, float $longitud): float
    {
        $radioTierra = 6_371_000;
        $dLat = deg2rad($latitud - $this->latitud);
        $dLon = deg2rad($longitud - $this->longitud);

        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->latitud)) * cos(deg2rad($latitud)) * sin($dLon / 2) ** 2;

        return 2 * $radioTierra * asin(min(1, sqrt($a)));
    }
}
