<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Kiosco;
use App\Models\PerfilFacial;
use App\Models\Usuario;
use App\Models\VerificacionFacial;
use App\Servicios\Facial\AnalisisRostro;
use App\Servicios\Facial\ProveedorFacial;
use App\Servicios\Facial\RostroDetectado;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Registro del rostro de un empleado (con consentimiento), verificación 1:1 (app móvil),
 * identificación 1:N (kiosco) y prueba de vida por reto (girar la cabeza entre capturas).
 * No se guardan imágenes: sólo plantillas cifradas y los puntajes de cada intento.
 */
class ServicioReconocimientoFacial
{
    public function __construct(private readonly ProveedorFacial $motor) {}

    /**
     * @param  list<string>  $imagenes  bytes JPEG/PNG
     */
    public function registrar(Empleado $empleado, array $imagenes, Usuario $usuario): PerfilFacial
    {
        $minimo = config('facial.capturas_minimas');
        $maximo = config('facial.capturas_maximas');

        if (count($imagenes) < $minimo || count($imagenes) > $maximo) {
            throw new ErrorNegocio('CAPTURAS_INSUFICIENTES', "Se necesitan de {$minimo} a {$maximo} fotos del rostro.", 422);
        }

        $analisis = $this->analizarTodas($imagenes);
        $umbral = (float) config('facial.umbral_coincidencia');

        // Todas las fotos deben ser de la misma persona.
        foreach ($analisis as $i => $a) {
            foreach (array_slice($analisis, $i + 1) as $b) {
                if ($this->motor->similitud($a->plantilla, $b->plantilla) < $umbral) {
                    throw new ErrorNegocio('FOTOS_INCONSISTENTES', 'Las fotos no parecen ser de la misma persona. Tómelas de nuevo.', 422);
                }
            }
        }

        $plantillas = array_map(fn (AnalisisRostro $a) => $a->plantilla, $analisis);

        // Una persona no puede quedar registrada como dos empleados.
        $duplicado = $this->mejoresCandidatos($empleado->empresa, $plantillas[0], excluirEmpleado: $empleado->id)[0] ?? null;
        if ($duplicado && $duplicado['puntaje'] >= $umbral + 0.1) {
            $otro = Empleado::find($duplicado['empleado_id']);
            throw new ErrorNegocio('ROSTRO_DUPLICADO', "Ese rostro ya está registrado para el empleado #{$otro?->numero_empleado}.", 422);
        }

        return DB::transaction(function () use ($empleado, $plantillas, $analisis, $usuario) {
            PerfilFacial::where('empleado_id', $empleado->id)->activos()->get()
                ->each(fn (PerfilFacial $p) => $this->marcarRevocado($p, 'Reemplazado por un nuevo registro.', $usuario));

            return PerfilFacial::create([
                'empresa_id' => $empleado->empresa_id,
                'empleado_id' => $empleado->id,
                'plantilla' => $plantillas,
                'muestra' => count($plantillas),
                'calidad' => round(array_sum(array_map(fn ($a) => $a->rostro->confianza, $analisis)) / count($analisis), 3),
                'version_modelo' => config('facial.version_modelo'),
                'estatus' => PerfilFacial::ACTIVO,
                'version_aviso' => config('facial.version_aviso'),
                'fecha_consentimiento' => CarbonImmutable::now('UTC'),
                'registrado_por' => $usuario->id,
            ]);
        });
    }

    /** Revoca el registro y borra la plantilla (derecho de cancelación del titular). */
    public function revocar(PerfilFacial $perfil, string $motivo, Usuario $usuario): PerfilFacial
    {
        if ($perfil->estatus !== PerfilFacial::ACTIVO) {
            throw new ErrorNegocio('PERFIL_NO_ACTIVO', 'El registro facial ya estaba revocado.', 422);
        }

        $this->marcarRevocado($perfil, $motivo, $usuario);

        return $perfil;
    }

    private function marcarRevocado(PerfilFacial $perfil, string $motivo, Usuario $usuario): void
    {
        $perfil->update([
            'estatus' => PerfilFacial::REVOCADO,
            'plantilla' => null,
            'revocado_por' => $usuario->id,
            'fecha_revocacion' => CarbonImmutable::now('UTC'),
            'motivo_revocacion' => $motivo,
        ]);
    }

    /**
     * Verificación 1:1: ¿las capturas son del empleado? Con prueba de vida exige que la cabeza gire entre capturas.
     * Siempre registra el intento; no lanza error si no coincide (lo decide quien llama).
     *
     * @param  list<string>  $imagenes
     */
    public function verificar(Empleado $empleado, array $imagenes, bool $pruebaVida, string $contexto, ?Kiosco $kiosco = null): VerificacionFacial
    {
        $inicio = hrtime(true);
        // Consulta directa (no la relación en caché): el registro pudo cambiar en este mismo proceso.
        $perfil = $empleado->perfilFacial()->first();
        $base = ['empresa_id' => $empleado->empresa_id, 'empleado_id' => $empleado->id, 'kiosco_id' => $kiosco?->id, 'contexto' => $contexto, 'captura' => count($imagenes)];

        if (! $perfil?->plantilla) {
            return $this->registrarIntento($base, VerificacionFacial::SIN_PERFIL, $inicio);
        }

        $analisis = $this->analizarRegistrando($imagenes, $base, $inicio);
        [$frontal, $giro, $mismaPersona] = $this->resumen($analisis);
        $puntaje = $this->puntaje($frontal->plantilla, $perfil->plantilla);

        $resultado = match (true) {
            $puntaje < (float) config('facial.umbral_coincidencia') => VerificacionFacial::NO_COINCIDE,
            ! $mismaPersona, $pruebaVida && ! $this->giroSuficiente($giro) => VerificacionFacial::PRUEBA_VIDA_FALLIDA,
            default => VerificacionFacial::COINCIDE,
        };

        return $this->registrarIntento([...$base, 'perfil_facial_id' => $perfil->id, 'puntaje_coincidencia' => $puntaje, 'giro_cabeza' => $giro], $resultado, $inicio);
    }

    /**
     * Identificación 1:N en un kiosco: el mejor candidato de la empresa debe superar el umbral y
     * al segundo por un margen; si no, no se identifica (mejor pedir otra captura que confundir personas).
     * La prueba de vida se evalúa después, según la política del empleado identificado.
     *
     * @param  list<string>  $imagenes
     */
    public function identificar(Kiosco $kiosco, array $imagenes): VerificacionFacial
    {
        $inicio = hrtime(true);
        $base = ['empresa_id' => $kiosco->empresa_id, 'kiosco_id' => $kiosco->id, 'contexto' => 'kiosco', 'captura' => count($imagenes)];

        $analisis = $this->analizarRegistrando($imagenes, $base, $inicio);
        [$frontal, $giro, $mismaPersona] = $this->resumen($analisis);
        $candidatos = $this->mejoresCandidatos($kiosco->empresa, $frontal->plantilla);
        [$primero, $segundo] = [$candidatos[0] ?? null, $candidatos[1] ?? null];

        $umbral = (float) config('facial.umbral_coincidencia');
        $resultado = match (true) {
            ! $primero || $primero['puntaje'] < $umbral => VerificacionFacial::NO_COINCIDE,
            $segundo && (float) config('facial.margen_identificacion') > $primero['puntaje'] - $segundo['puntaje'] => VerificacionFacial::AMBIGUO,
            ! $mismaPersona => VerificacionFacial::PRUEBA_VIDA_FALLIDA,
            default => VerificacionFacial::COINCIDE,
        };

        $identificado = $resultado === VerificacionFacial::COINCIDE || $resultado === VerificacionFacial::PRUEBA_VIDA_FALLIDA;

        return $this->registrarIntento([
            ...$base,
            'empleado_id' => $identificado ? $primero['empleado_id'] : null,
            'perfil_facial_id' => $identificado ? $primero['perfil_id'] : null,
            'puntaje_coincidencia' => $primero['puntaje'] ?? null,
            'puntaje_segundo' => $segundo['puntaje'] ?? null,
            'giro_cabeza' => $giro,
        ], $resultado, $inicio);
    }

    public function giroSuficiente(?float $giro): bool
    {
        return $giro !== null && $giro >= (float) config('facial.giro_minimo_prueba_vida');
    }

    /**
     * Giro horizontal aproximado de la cabeza: posición de la nariz respecto al punto medio de los ojos,
     * en anchos entre ojos (0 = de frente). Una foto plana que se inclina conserva esta proporción.
     */
    public static function giro(RostroDetectado $rostro): float
    {
        [$ojoDerecho, $ojoIzquierdo, $nariz] = $rostro->puntos;
        $medio = ($ojoDerecho[0] + $ojoIzquierdo[0]) / 2;
        $ancho = max(1.0, abs($ojoIzquierdo[0] - $ojoDerecho[0]));

        return ($nariz[0] - $medio) / $ancho;
    }

    /** @return list<AnalisisRostro> */
    private function analizarTodas(array $imagenes): array
    {
        $analisis = [];

        foreach (array_values($imagenes) as $i => $imagen) {
            try {
                $analisis[] = $this->motor->analizar($imagen);
            } catch (ErrorNegocio $error) {
                throw count($imagenes) > 1
                    ? new ErrorNegocio($error->codigo, 'Foto '.($i + 1).': '.$error->getMessage(), $error->estado)
                    : $error;
            }
        }

        return $analisis;
    }

    /** Como analizarTodas, pero deja constancia del intento si alguna foto no sirve. */
    private function analizarRegistrando(array $imagenes, array $base, int $inicio): array
    {
        try {
            return $this->analizarTodas($imagenes);
        } catch (ErrorNegocio $error) {
            $this->registrarIntento($base, VerificacionFacial::SIN_ROSTRO, $inicio);
            throw $error;
        }
    }

    /**
     * La captura más de frente (para comparar), cuánto giró la cabeza y si todas son de la misma persona.
     *
     * @param  list<AnalisisRostro>  $analisis
     * @return array{0: AnalisisRostro, 1: ?float, 2: bool}
     */
    private function resumen(array $analisis): array
    {
        $giros = array_map(fn (AnalisisRostro $a) => self::giro($a->rostro), $analisis);
        $frontal = $analisis[array_search(min(array_map('abs', $giros)), array_map('abs', $giros), true)];
        $umbral = (float) config('facial.umbral_coincidencia');

        $mismaPersona = array_filter($analisis, fn (AnalisisRostro $a) => $this->motor->similitud($a->plantilla, $frontal->plantilla) < $umbral) === [];

        return [$frontal, count($giros) > 1 ? round(max($giros) - min($giros), 3) : null, $mismaPersona];
    }

    /** Mayor similitud contra las muestras de un perfil. */
    private function puntaje(array $plantilla, array $muestras): float
    {
        return round(max(array_map(fn (array $m) => $this->motor->similitud($plantilla, $m), $muestras)), 4);
    }

    /**
     * Perfiles activos de la empresa ordenados por parecido.
     *
     * @return list<array{empleado_id: int, perfil_id: int, puntaje: float}>
     */
    private function mejoresCandidatos(Empresa $empresa, array $plantilla, ?int $excluirEmpleado = null): array
    {
        $candidatos = [];

        $empresa->perfilesFaciales()->activos()
            ->whereNotNull('plantilla')
            ->when($excluirEmpleado, fn ($q, $id) => $q->where('empleado_id', '!=', $id))
            ->whereHas('empleado', fn ($q) => $q->where('estatus', Empleado::ALTA))
            ->lazyById(200)
            ->each(function (PerfilFacial $perfil) use ($plantilla, &$candidatos) {
                $candidatos[] = ['empleado_id' => $perfil->empleado_id, 'perfil_id' => $perfil->id, 'puntaje' => $this->puntaje($plantilla, $perfil->plantilla)];
            });

        usort($candidatos, fn ($a, $b) => $b['puntaje'] <=> $a['puntaje']);

        return $candidatos;
    }

    private function registrarIntento(array $datos, string $resultado, int $inicio): VerificacionFacial
    {
        return VerificacionFacial::create([
            ...$datos,
            'resultado' => $resultado,
            'milisegundo' => (int) ((hrtime(true) - $inicio) / 1e6),
        ]);
    }
}
