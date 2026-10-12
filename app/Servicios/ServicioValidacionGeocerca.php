<?php

namespace App\Servicios;

use App\Models\Empresa;
use App\Models\UbicacionLaboral;
use Illuminate\Support\Collection;

/**
 * Ubica una lectura GPS respecto a las ubicaciones de la empresa: la más cercana y si cae dentro de su radio.
 */
class ServicioValidacionGeocerca
{
    /**
     * Si la política restringe la ubicación se compara sólo contra las ubicaciones que permite;
     * si no, contra todas las activas de la empresa (sólo como referencia para los reportes).
     *
     * @return array{ubicacion: ?UbicacionLaboral, distancia: ?int, dentro: ?bool}
     */
    public function evaluar(Empresa $empresa, PoliticaEfectiva $politica, float $latitud, float $longitud): array
    {
        /** @var Collection<int, UbicacionLaboral> $candidatas */
        $candidatas = $politica->reglas['restringe_ubicacion']
            ? $politica->ubicaciones
            : $empresa->ubicaciones()->where('activo', true)->get();

        $cercana = $candidatas
            ->map(fn (UbicacionLaboral $u) => ['ubicacion' => $u, 'distancia' => (int) round($u->distanciaA($latitud, $longitud))])
            ->sortBy('distancia')
            ->first();

        if (! $cercana) {
            return ['ubicacion' => null, 'distancia' => null, 'dentro' => null];
        }

        return [
            'ubicacion' => $cercana['ubicacion'],
            'distancia' => $cercana['distancia'],
            'dentro' => $cercana['distancia'] <= $cercana['ubicacion']->radio_metro,
        ];
    }

    /** "850 m" o "1.2 km". */
    public static function describirDistancia(int $metros): string
    {
        return $metros < 1000 ? "{$metros} m" : number_format($metros / 1000, 1).' km';
    }
}
