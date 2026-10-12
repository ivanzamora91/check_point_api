<?php

namespace App\Servicios;

use App\Models\Empleado;
use App\Models\PoliticaAsistencia;
use App\Models\VersionPolitica;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Política efectiva de un empleado: por cada campo gana el nivel más específico que lo define
 * (empleado → puesto → departamento → empresa), con dos reglas de seguridad que no se relajan:
 * la prueba de vida se exige si cualquier nivel la exige y la precisión GPS usa la más estricta.
 */
class ResolvedorPoliticaAsistencia
{
    public function __construct(private readonly ServicioPoliticas $politicas) {}

    /**
     * Memoria por instancia: el motor resuelve la política de cada empleado para cada día de un periodo y
     * las políticas no cambian a mitad de una corrida. Cada petición o trabajo usa una instancia nueva.
     *
     * @var array<int, true>
     */
    private array $empresasListas = [];

    /** @var array<string, PoliticaAsistencia|null> "empresa|nivel|referencia" => política con sus versiones */
    private array $politicasCargadas = [];

    /** @var array<int, Collection> empleado => asignaciones laborales */
    private array $asignaciones = [];

    public function resolver(Empleado $empleado, ?string $fecha = null): PoliticaEfectiva
    {
        $empresa = $empleado->empresa;
        $fecha ??= CarbonImmutable::now($empresa->zona_horaria)->toDateString();

        if (! isset($this->empresasListas[$empresa->id])) {
            $this->politicas->politicaEmpresa($empresa);
            $this->empresasListas[$empresa->id] = true;
        }

        $asignacion = ($this->asignaciones[$empleado->id] ??= $empleado->asignaciones()->orderByDesc('fecha_inicio')->get())
            ->first(fn ($a) => $a->fecha_inicio->toDateString() <= $fecha && ($a->fecha_fin === null || $a->fecha_fin->toDateString() >= $fecha));
        $referencias = [
            PoliticaAsistencia::EMPLEADO => $empleado->id,
            PoliticaAsistencia::PUESTO => $asignacion?->puesto_id,
            PoliticaAsistencia::DEPARTAMENTO => $asignacion?->departamento_id,
            PoliticaAsistencia::EMPRESA => null,
        ];

        /** @var array<string, VersionPolitica> $versiones nivel => versión vigente, en orden de prioridad */
        $versiones = [];

        foreach (PoliticaAsistencia::PRIORIDAD as $nivel) {
            if ($nivel !== PoliticaAsistencia::EMPRESA && $referencias[$nivel] === null) {
                continue;
            }

            $clave = "{$empresa->id}|{$nivel}|{$referencias[$nivel]}";

            if (! array_key_exists($clave, $this->politicasCargadas)) {
                $this->politicasCargadas[$clave] = PoliticaAsistencia::query()
                    ->where(['empresa_id' => $empresa->id, 'nivel' => $nivel, 'referencia_id' => $referencias[$nivel], 'activo' => true])
                    ->with(['versiones' => fn ($q) => $q->orderByDesc('fecha_inicio_vigencia'), 'versiones.ubicaciones'])
                    ->first();
            }

            $version = $this->politicasCargadas[$clave]?->versiones->first(fn (VersionPolitica $v) => $v->fecha_inicio_vigencia->toDateString() <= $fecha
                && ($v->fecha_fin_vigencia === null || $v->fecha_fin_vigencia->toDateString() >= $fecha));

            if ($version) {
                $versiones[$nivel] = $version;
            }
        }

        $reglas = [];
        $origen = [];

        foreach (VersionPolitica::CAMPOS_REGLA as $campo) {
            foreach ($versiones as $nivel => $version) {
                if ($version->{$campo} !== null) {
                    $reglas[$campo] = $version->{$campo};
                    $origen[$campo] = $nivel;
                    break;
                }
            }
        }

        // Seguridad: ningún nivel puede relajar lo que otro exige.
        $exigenPruebaVida = array_keys(array_filter($versiones, fn ($v) => $v->requiere_prueba_vida === true));
        if ($exigenPruebaVida) {
            $reglas['requiere_prueba_vida'] = true;
            $origen['requiere_prueba_vida'] = $exigenPruebaVida[0];
        }

        $precisiones = array_filter(array_map(fn ($v) => $v->precision_maxima_metro, $versiones), fn ($p) => $p !== null);
        if ($precisiones) {
            $reglas['precision_maxima_metro'] = min($precisiones);
            $origen['precision_maxima_metro'] = array_search(min($precisiones), $precisiones, true);
        }

        $nivelUbicacion = $origen['restringe_ubicacion'] ?? null;
        $ubicaciones = ($reglas['restringe_ubicacion'] ?? false) && $nivelUbicacion
            ? $versiones[$nivelUbicacion]->ubicaciones->where('activo', true)->values()
            : collect();

        return new PoliticaEfectiva(
            $fecha,
            $reglas,
            $origen,
            $ubicaciones,
            array_map(fn ($v) => $v->id, $versiones),
        );
    }
}
