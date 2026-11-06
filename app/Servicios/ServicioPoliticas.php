<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Departamento;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\PoliticaAsistencia;
use App\Models\Puesto;
use App\Models\Usuario;
use App\Models\VersionPolitica;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Políticas de checada por nivel (empresa, departamento, puesto, empleado) con versiones por vigencia.
 * Las versiones que ya rigieron no se modifican: un cambio crea una versión nueva desde una fecha.
 */
class ServicioPoliticas
{
    /** Desde cuándo rige la política inicial de una empresa (cubre cualquier fecha histórica). */
    private const INICIO_HISTORICO = '2000-01-01';

    /** La política de nivel empresa siempre existe; se crea con valores iniciales la primera vez. */
    public function politicaEmpresa(Empresa $empresa): PoliticaAsistencia
    {
        return DB::transaction(function () use ($empresa) {
            $politica = PoliticaAsistencia::firstOrCreate(
                ['empresa_id' => $empresa->id, 'nivel' => PoliticaAsistencia::EMPRESA, 'referencia_id' => null],
            );

            if (! $politica->versiones()->exists()) {
                $politica->versiones()->create([
                    ...VersionPolitica::VALORES_INICIALES,
                    'version' => 1,
                    'fecha_inicio_vigencia' => self::INICIO_HISTORICO,
                    'motivo' => 'Política inicial',
                ]);
            }

            return $politica;
        });
    }

    /**
     * Crea la excepción de un departamento, puesto o empleado con su primera versión.
     */
    public function crearExcepcion(Empresa $empresa, string $nivel, int $referenciaId, array $datos, Usuario $usuario): PoliticaAsistencia
    {
        $this->validarReferencia($empresa, $nivel, $referenciaId);

        $existente = PoliticaAsistencia::where([
            'empresa_id' => $empresa->id, 'nivel' => $nivel, 'referencia_id' => $referenciaId,
        ])->first();

        if ($existente && $this->sigueVigente($existente)) {
            throw new ErrorNegocio('POLITICA_EXISTENTE', 'Ya existe una política para ese '.$nivel.'. Edítela para crear una versión nueva.', 422);
        }

        return DB::transaction(function () use ($empresa, $nivel, $referenciaId, $datos, $usuario, $existente) {
            $politica = $existente ?? PoliticaAsistencia::create([
                'empresa_id' => $empresa->id, 'nivel' => $nivel, 'referencia_id' => $referenciaId,
            ]);
            $politica->update(['activo' => true]);

            $this->nuevaVersion($politica, $datos, $usuario);

            return $politica;
        });
    }

    /**
     * Registra los cambios a partir de una fecha (hoy o futura). Si ya hay una versión que empieza
     * ese mismo día, se corrige en lugar de crear otra.
     *
     * @param  array  $datos  campos de VersionPolitica::CAMPOS_REGLA, ubicacion_ids, fecha_inicio_vigencia, motivo
     */
    public function nuevaVersion(PoliticaAsistencia $politica, array $datos, Usuario $usuario): VersionPolitica
    {
        $empresa = $politica->empresa;
        $hoy = CarbonImmutable::now($empresa->zona_horaria)->toDateString();
        $inicio = $datos['fecha_inicio_vigencia'] ?? $hoy;

        if ($inicio < $hoy) {
            throw new ErrorNegocio('FECHA_PASADA', 'Los cambios sólo pueden regir desde hoy en adelante, para no alterar asistencias ya registradas.', 422);
        }

        $reglas = Arr::only($datos, VersionPolitica::CAMPOS_REGLA);

        if ($politica->nivel === PoliticaAsistencia::EMPRESA) {
            // La política de empresa es la base: no puede heredar de nadie.
            $faltantes = array_filter(VersionPolitica::CAMPOS_REGLA, fn ($campo) => ($reglas[$campo] ?? null) === null);
            if ($faltantes) {
                throw new ErrorNegocio('POLITICA_INCOMPLETA', 'La política de la empresa debe definir todos los campos.', 422, ['campos' => array_values($faltantes)]);
            }
        }

        $ubicaciones = $datos['ubicacion_ids'] ?? [];

        if (($reglas['restringe_ubicacion'] ?? null) === true && $ubicaciones === []) {
            throw new ErrorNegocio('SIN_UBICACIONES', 'Elija al menos una ubicación permitida o permita checar desde cualquier lugar.', 422);
        }

        return DB::transaction(function () use ($politica, $reglas, $ubicaciones, $inicio, $datos, $usuario) {
            $ultima = $politica->versiones()->latest('fecha_inicio_vigencia')->latest('version')->first();

            if ($ultima && $inicio < $ultima->fecha_inicio_vigencia->toDateString()) {
                throw new ErrorNegocio(
                    'VERSION_PROGRAMADA',
                    'Ya hay un cambio programado desde el '.$ultima->fecha_inicio_vigencia->format('d/m/Y').'. Edite ese cambio o use una fecha posterior.',
                    422,
                );
            }

            $valores = [
                ...array_fill_keys(VersionPolitica::CAMPOS_REGLA, null),
                ...$reglas,
                'fecha_fin_vigencia' => null,
                'creado_por' => $usuario->id,
                'motivo' => $datos['motivo'] ?? null,
            ];

            if ($ultima && $inicio === $ultima->fecha_inicio_vigencia->toDateString()) {
                $ultima->update($valores);
                $version = $ultima;
            } else {
                if ($ultima && ($ultima->fecha_fin_vigencia === null || $ultima->fecha_fin_vigencia->toDateString() >= $inicio)) {
                    $ultima->update(['fecha_fin_vigencia' => CarbonImmutable::parse($inicio)->subDay()->toDateString()]);
                }

                $version = $politica->versiones()->create([
                    ...$valores,
                    'version' => ($ultima?->version ?? 0) + 1,
                    'fecha_inicio_vigencia' => $inicio,
                ]);
            }

            $version->ubicaciones()->sync(($reglas['restringe_ubicacion'] ?? null) === true ? $ubicaciones : []);

            return $version->refresh();
        });
    }

    /**
     * Termina una excepción desde una fecha: a partir de ahí el nivel vuelve a heredar.
     */
    public function finalizar(PoliticaAsistencia $politica, ?string $fecha): void
    {
        if ($politica->nivel === PoliticaAsistencia::EMPRESA) {
            throw new ErrorNegocio('POLITICA_BASE', 'La política de la empresa no se puede eliminar; edítela.', 422);
        }

        $hoy = CarbonImmutable::now($politica->empresa->zona_horaria)->toDateString();
        $fecha ??= $hoy;

        if ($fecha < $hoy) {
            throw new ErrorNegocio('FECHA_PASADA', 'La excepción sólo puede terminar de hoy en adelante.', 422);
        }

        DB::transaction(function () use ($politica, $fecha) {
            // Cambios que aún no empiezan se descartan; el vigente termina el día anterior.
            $politica->versiones()->whereDate('fecha_inicio_vigencia', '>=', $fecha)->delete();
            $politica->versiones()->whereNull('fecha_fin_vigencia')
                ->update(['fecha_fin_vigencia' => CarbonImmutable::parse($fecha)->subDay()->toDateString()]);

            if (! $politica->versiones()->exists()) {
                $politica->delete();
            }
        });
    }

    /**
     * Descarta el cambio programado más reciente (el que aún no empieza): la versión anterior
     * vuelve a regir sin fecha de fin. Si la política no tenía otra versión, se elimina.
     */
    public function cancelarProgramada(PoliticaAsistencia $politica): void
    {
        $hoy = CarbonImmutable::now($politica->empresa->zona_horaria)->toDateString();
        $programada = $politica->versiones()->whereDate('fecha_inicio_vigencia', '>', $hoy)
            ->latest('fecha_inicio_vigencia')->latest('version')->first();

        if (! $programada) {
            throw new ErrorNegocio('SIN_CAMBIO_PROGRAMADO', 'Esta política no tiene un cambio programado.', 422);
        }

        DB::transaction(function () use ($politica, $programada) {
            $anterior = $politica->versiones()->whereKeyNot($programada->id)
                ->latest('fecha_inicio_vigencia')->latest('version')->first();

            $programada->delete();

            // Sólo se reabre si terminaba justo antes del cambio (no si la excepción se había terminado).
            if ($anterior?->fecha_fin_vigencia?->toDateString() === $programada->fecha_inicio_vigencia->subDay()->toDateString()) {
                $anterior->update(['fecha_fin_vigencia' => null]);
            }

            if (! $politica->versiones()->exists()) {
                $politica->delete();
            }
        });
    }

    /** Tiene una versión que rige hoy o en el futuro (una excepción terminada sólo conserva su historial). */
    public function sigueVigente(PoliticaAsistencia $politica): bool
    {
        $hoy = CarbonImmutable::now($politica->empresa->zona_horaria)->toDateString();

        return $politica->versiones()
            ->where(fn ($q) => $q->whereNull('fecha_fin_vigencia')->orWhereDate('fecha_fin_vigencia', '>=', $hoy))
            ->exists();
    }

    private function validarReferencia(Empresa $empresa, string $nivel, int $referenciaId): void
    {
        $modelo = match ($nivel) {
            PoliticaAsistencia::DEPARTAMENTO => Departamento::class,
            PoliticaAsistencia::PUESTO => Puesto::class,
            PoliticaAsistencia::EMPLEADO => Empleado::class,
            default => throw new ErrorNegocio('NIVEL_INVALIDO', 'Nivel de política no válido.', 422),
        };

        if (! $modelo::where('empresa_id', $empresa->id)->whereKey($referenciaId)->exists()) {
            throw new ErrorNegocio('REFERENCIA_INVALIDA', 'El '.$nivel.' no pertenece a la empresa.', 422);
        }
    }
}
