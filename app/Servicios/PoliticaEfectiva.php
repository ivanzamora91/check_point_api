<?php

namespace App\Servicios;

use App\Models\UbicacionLaboral;
use Illuminate\Support\Collection;

/**
 * Reglas que aplican a un empleado en una fecha, ya combinadas entre niveles.
 */
final readonly class PoliticaEfectiva
{
    /**
     * @param  array<string, mixed>  $reglas  campo => valor final
     * @param  array<string, string>  $origen  campo => nivel que lo definió (empleado|puesto|departamento|empresa)
     * @param  Collection<int, UbicacionLaboral>  $ubicaciones  dónde puede checar si restringe_ubicacion
     * @param  array<string, int>  $versiones  nivel => id de la versión aplicada (para guardar en cada checada)
     */
    public function __construct(
        public string $fecha,
        public array $reglas,
        public array $origen,
        public Collection $ubicaciones,
        public array $versiones,
    ) {}

    /** Métodos de checada habilitados: boton, gps, facial, facial_gps, kiosco. */
    public function metodos(): array
    {
        return array_values(array_filter(
            ['boton', 'gps', 'facial', 'facial_gps', 'kiosco'],
            fn ($metodo) => $this->reglas["permite_{$metodo}"] ?? false,
        ));
    }

    public function permite(string $metodo): bool
    {
        return in_array($metodo, $this->metodos(), true);
    }

    public function toArray(): array
    {
        return [
            'fecha' => $this->fecha,
            'metodos' => $this->metodos(),
            'reglas' => $this->reglas,
            'origen' => $this->origen,
            'ubicaciones' => $this->ubicaciones->map(fn ($u) => $u->only(['id', 'nombre', 'latitud', 'longitud', 'radio_metro']))->values(),
            'versiones' => $this->versiones,
        ];
    }
}
