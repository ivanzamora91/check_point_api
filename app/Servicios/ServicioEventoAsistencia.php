<?php

namespace App\Servicios;

use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EventoAsistencia;
use App\Models\Kiosco;
use App\Models\UbicacionLaboral;
use App\Models\Usuario;
use App\Models\VerificacionFacial;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro y validación de checadas: idempotencia, política efectiva, geocerca, secuencia
 * (entrada → comida → salida), checadas fuera de línea y revisión manual.
 */
class ServicioEventoAsistencia
{
    /** Un evento anterior a este lapso ya no se considera parte de la jornada en curso. */
    public const HORAS_JORNADA = 18;

    /** Tolerancia al reloj del dispositivo adelantado respecto al servidor. */
    public const MINUTOS_RELOJ_ADELANTADO = 5;

    /** Una checada fuera de línea que llega después de esto se revisa a mano. */
    public const HORAS_SINCRONIZACION = 72;

    private const MODALIDADES_CON_CHECADA = ['por_checada', 'flexible'];

    public function __construct(
        private readonly ResolvedorPoliticaAsistencia $resolvedor,
        private readonly ServicioValidacionGeocerca $geocerca,
        private readonly ServicioCalendarioTurno $calendario,
        private readonly ServicioCalculoAsistencia $calculo,
        private readonly ServicioReconocimientoFacial $facial,
    ) {}

    /**
     * Checada con reconocimiento facial desde la app (siempre en línea): primero se verifica que el rostro
     * sea del empleado (y, si su política lo exige, la prueba de vida) y luego se registra como cualquier otra.
     *
     * @param  list<string>  $imagenes
     */
    public function registrarConRostro(Empleado $empleado, array $datos, array $imagenes): EventoAsistencia
    {
        if ($existente = $this->buscarPorClave($empleado, $datos['clave_idempotencia'])) {
            return $existente;
        }

        $politica = $this->resolvedor->resolver($empleado);
        $verificacion = $this->facial->verificar($empleado, $imagenes, (bool) $politica->reglas['requiere_prueba_vida'], $datos['origen'] ?? EventoAsistencia::ORIGEN_MOVIL);
        $this->exigirCoincidencia($verificacion);

        return $this->registrar($empleado, [...$datos, 'verificacion_facial_id' => $verificacion->id]);
    }

    /**
     * Checada en un kiosco: identifica al empleado entre los rostros registrados de la empresa (1:N),
     * aplica la prueba de vida si su política la exige y registra con la ubicación del kiosco.
     *
     * @param  list<string>  $imagenes
     */
    public function registrarEnKiosco(Kiosco $kiosco, array $imagenes, string $clave, ?string $tipo = null): EventoAsistencia
    {
        $existente = EventoAsistencia::where('clave_idempotencia', $clave)->first();
        if ($existente) {
            return $existente->kiosco_id === $kiosco->id ? $existente : throw new ErrorNegocio('CLAVE_DUPLICADA', 'La clave de la checada ya fue usada.', 409);
        }

        $verificacion = $this->facial->identificar($kiosco, $imagenes);

        if (in_array($verificacion->resultado, [VerificacionFacial::NO_COINCIDE, VerificacionFacial::AMBIGUO], true)) {
            throw new ErrorNegocio('NO_IDENTIFICADO', 'No se reconoció el rostro. Acérquese, mire a la cámara e intente de nuevo.', 422);
        }

        $empleado = Empleado::findOrFail($verificacion->empleado_id);
        $politica = $this->resolvedor->resolver($empleado);
        $exigeVida = (bool) $politica->reglas['requiere_prueba_vida'];

        if ($verificacion->resultado === VerificacionFacial::COINCIDE && $exigeVida && ! $this->facial->giroSuficiente($verificacion->giro_cabeza)) {
            $verificacion->update(['resultado' => VerificacionFacial::PRUEBA_VIDA_FALLIDA]);
        }
        $this->exigirCoincidencia($verificacion);
        $this->evitarChecadaRepetida($empleado);

        // El kiosco no sabe quién está frente a la cámara: "comida" es salir o regresar, según le toque.
        if ($tipo === 'comida') {
            $siguientes = $this->secuencia($empleado, CarbonImmutable::now('UTC'), $politica)[1];
            $tipo = collect([EventoAsistencia::SALIDA_COMIDA, EventoAsistencia::REGRESO_COMIDA])->first(fn ($t) => in_array($t, $siguientes, true))
                ?? throw new ErrorNegocio('SIN_COMIDA', 'No le corresponde registrar comida en este momento.', 422);
        }

        return $this->registrar($empleado, [
            'clave_idempotencia' => $clave,
            'metodo' => 'kiosco',
            'tipo' => $tipo,
            'kiosco' => $kiosco,
            'verificacion_facial_id' => $verificacion->id,
        ]);
    }

    /**
     * El kiosco inicia la checada solo al ver un rostro: si la persona se queda frente a la cámara, no debe
     * registrarse otra checada (p. ej. una salida justo después de su entrada).
     */
    private function evitarChecadaRepetida(Empleado $empleado): void
    {
        $minutos = (int) config('facial.minutos_entre_checadas_kiosco');
        $reciente = EventoAsistencia::validos()
            ->where('empleado_id', $empleado->id)
            ->where('fecha_hora_evento', '>=', CarbonImmutable::now('UTC')->subMinutes($minutos))
            ->latest('fecha_hora_evento')
            ->first();

        if ($reciente === null) {
            return;
        }

        $tipo = [
            EventoAsistencia::ENTRADA => 'entrada',
            EventoAsistencia::SALIDA => 'salida',
            EventoAsistencia::SALIDA_COMIDA => 'salida a comer',
            EventoAsistencia::REGRESO_COMIDA => 'regreso de comer',
        ][$reciente->tipo] ?? $reciente->tipo;
        $hora = $reciente->fecha_hora_evento->setTimezone($empleado->empresa->zona_horaria)->format('H:i');

        throw new ErrorNegocio(
            'CHECADA_RECIENTE',
            "{$empleado->nombreCompleto()}: su {$tipo} ya quedó registrada a las {$hora}.",
            422,
            ['empleado' => $empleado->nombreCompleto(), 'tipo' => $reciente->tipo, 'hora' => $hora],
        );
    }

    private function exigirCoincidencia(VerificacionFacial $verificacion): void
    {
        match ($verificacion->resultado) {
            VerificacionFacial::COINCIDE => null,
            VerificacionFacial::SIN_PERFIL => throw new ErrorNegocio('SIN_PERFIL_FACIAL', 'Aún no tiene su rostro registrado. Pida a Recursos Humanos que lo registre.', 422),
            VerificacionFacial::PRUEBA_VIDA_FALLIDA => throw new ErrorNegocio('PRUEBA_VIDA_FALLIDA', 'No se comprobó que sea una persona presente: gire levemente la cabeza mientras se toman las fotos.', 422),
            default => throw new ErrorNegocio('ROSTRO_NO_COINCIDE', 'El rostro no coincide con el registrado. Intente de frente y con buena luz.', 422),
        };
    }

    /**
     * Checada del propio empleado.
     * - En línea: si no cumple la política se lanza ErrorNegocio y no se guarda nada (la app avisa al momento).
     * - Fuera de línea: siempre se guarda; lo que no cumple queda pendiente de revisión.
     * - Con una clave de idempotencia ya registrada devuelve ese mismo evento.
     *
     * @param  array{clave_idempotencia: string, metodo: string, tipo?: ?string, es_fuera_linea?: bool,
     *     fecha_hora_dispositivo?: ?string, latitud?: ?float, longitud?: ?float, precision_metro?: ?int,
     *     identificador_dispositivo?: ?string}  $datos
     */
    public function registrar(Empleado $empleado, array $datos): EventoAsistencia
    {
        if ($existente = $this->buscarPorClave($empleado, $datos['clave_idempotencia'])) {
            return $existente;
        }

        try {
            $evento = DB::transaction(function () use ($empleado, $datos) {
                // Serializa las checadas del mismo empleado para que dos toques no pasen la secuencia a la vez.
                Empleado::whereKey($empleado->id)->lockForUpdate()->first();

                return $this->crear($empleado, $datos);
            });
        } catch (UniqueConstraintViolationException $error) {
            // La misma clave llegó dos veces al mismo tiempo: gana la primera.
            return $this->buscarPorClave($empleado, $datos['clave_idempotencia']) ?? throw $error;
        }

        $this->calculo->recalcularPorEvento($evento);

        return $evento;
    }

    private function buscarPorClave(Empleado $empleado, string $clave): ?EventoAsistencia
    {
        $evento = EventoAsistencia::where('clave_idempotencia', $clave)->first();

        if ($evento && $evento->empleado_id !== $empleado->id) {
            throw new ErrorNegocio('CLAVE_DUPLICADA', 'La clave de la checada ya fue usada.', 409);
        }

        return $evento;
    }

    private function crear(Empleado $empleado, array $datos): EventoAsistencia
    {
        $empresa = $empleado->empresa;
        $ahora = CarbonImmutable::now('UTC');
        $fueraLinea = (bool) ($datos['es_fuera_linea'] ?? false);
        $dispositivo = isset($datos['fecha_hora_dispositivo'])
            ? CarbonImmutable::parse($datos['fecha_hora_dispositivo'])->utc()
            : null;

        // En línea manda el reloj del servidor (el del teléfono se puede manipular); fuera de línea no hay otro.
        $momento = $fueraLinea && $dispositivo ? $dispositivo : $ahora;
        $fecha = $momento->setTimezone($empresa->zona_horaria)->toDateString();
        $politica = $this->resolvedor->resolver($empleado, $fecha);

        /** @var Kiosco|null $kiosco */
        $kiosco = $datos['kiosco'] ?? null;
        $latitud = $datos['latitud'] ?? null;
        $longitud = $datos['longitud'] ?? null;
        $precision = isset($datos['precision_metro']) ? (int) ceil($datos['precision_metro']) : null;
        $lugar = match (true) {
            // El kiosco está fijo en su ubicación.
            $kiosco !== null => ['ubicacion' => $kiosco->ubicacion, 'distancia' => $kiosco->ubicacion ? 0 : null, 'dentro' => $kiosco->ubicacion ? true : null],
            $latitud !== null && $longitud !== null => $this->geocerca->evaluar($empresa, $politica, (float) $latitud, (float) $longitud),
            default => ['ubicacion' => null, 'distancia' => null, 'dentro' => null],
        };

        [$ultimo, $siguientes] = $this->secuencia($empleado, $momento, $politica);
        $tipo = $datos['tipo'] ?? $siguientes[0];

        $problemas = $this->validar($empleado, $fecha, $politica, $datos['metodo'], $tipo, $precision, $lugar, $ultimo, $siguientes, $latitud !== null, $kiosco);

        if ($fueraLinea) {
            $problemas = [...$problemas, ...$this->validarFueraLinea($politica, $dispositivo, $ahora)];
        }

        $definitivo = collect($problemas)->firstWhere(0, 'EMPLEADO_INACTIVO');

        if (! $fueraLinea && $problemas) {
            [$codigo, $mensaje] = $problemas[0];
            throw new ErrorNegocio($codigo, $mensaje, 422);
        }

        return EventoAsistencia::create([
            'empresa_id' => $empresa->id,
            'empleado_id' => $empleado->id,
            'tipo' => $tipo,
            'metodo' => $datos['metodo'],
            'origen' => $kiosco ? EventoAsistencia::ORIGEN_KIOSCO : ($datos['origen'] ?? EventoAsistencia::ORIGEN_MOVIL),
            'fecha_hora_evento' => $momento,
            'fecha_hora_dispositivo' => $dispositivo,
            'fecha_hora_recepcion' => $ahora,
            'es_fuera_linea' => $fueraLinea,
            'latitud' => $latitud,
            'longitud' => $longitud,
            'precision_metro' => $precision,
            'ubicacion_laboral_id' => $lugar['ubicacion']?->id,
            'distancia_metro' => $lugar['distancia'],
            'es_dentro_geocerca' => $lugar['dentro'],
            'identificador_dispositivo' => $datos['identificador_dispositivo'] ?? null,
            'verificacion_facial_id' => $datos['verificacion_facial_id'] ?? null,
            'kiosco_id' => $kiosco?->id,
            'politica_aplicada' => [
                'versiones' => $politica->versiones,
                'metodos' => $politica->metodos(),
                'restringe_ubicacion' => $politica->reglas['restringe_ubicacion'],
                'precision_maxima_metro' => $politica->reglas['precision_maxima_metro'],
                'requiere_prueba_vida' => $politica->reglas['requiere_prueba_vida'],
            ],
            'estatus' => match (true) {
                $definitivo !== null => EventoAsistencia::RECHAZADO,
                $problemas !== [] => EventoAsistencia::PENDIENTE,
                default => EventoAsistencia::ACEPTADO,
            },
            'codigo_motivo' => $problemas[0][0] ?? null,
            'motivo' => $problemas ? Str::limit(implode(' ', array_column($problemas, 1)), 250) : null,
            'clave_idempotencia' => $datos['clave_idempotencia'],
        ]);
    }

    /**
     * @param  array{ubicacion: ?UbicacionLaboral, distancia: ?int, dentro: ?bool}  $lugar
     * @return list<array{0: string, 1: string}> [codigo, mensaje]
     */
    private function validar(
        Empleado $empleado,
        string $fecha,
        PoliticaEfectiva $politica,
        string $metodo,
        string $tipo,
        ?int $precision,
        array $lugar,
        ?EventoAsistencia $ultimo,
        array $siguientes,
        bool $conUbicacion,
        ?Kiosco $kiosco = null,
    ): array {
        if ($fecha < $empleado->fecha_alta->toDateString() || ($empleado->fecha_baja && $fecha > $empleado->fecha_baja->toDateString())) {
            return [['EMPLEADO_INACTIVO', 'El empleado no estaba dado de alta en esa fecha.']];
        }

        $problemas = [];
        $reglas = $politica->reglas;

        if (! $politica->permite($metodo)) {
            $problemas[] = ['METODO_NO_PERMITIDO', 'Su política de checada no permite este método.'];
        }

        if ($kiosco) {
            if ($reglas['restringe_ubicacion'] && ! $politica->ubicaciones->contains('id', $kiosco->ubicacion_laboral_id)) {
                $problemas[] = ['FUERA_DE_UBICACION', 'Este kiosco no está en una de sus ubicaciones autorizadas.'];
            }
        } elseif (in_array($metodo, ['gps', 'facial_gps'], true) || $reglas['restringe_ubicacion']) {
            // La restricción de ubicación aplica aunque el método sea el botón.
            if (! $conUbicacion) {
                $problemas[] = ['UBICACION_REQUERIDA', 'Se necesita su ubicación para registrar la checada. Active el GPS.'];
            } elseif ($precision === null || $precision > $reglas['precision_maxima_metro']) {
                $problemas[] = ['PRECISION_INSUFICIENTE', sprintf(
                    'La precisión de su ubicación (%s) es insuficiente; se requieren %d m o menos. Intente en un lugar abierto.',
                    $precision === null ? 'desconocida' : "{$precision} m",
                    $reglas['precision_maxima_metro'],
                )];
            } elseif ($reglas['restringe_ubicacion'] && ! $lugar['dentro']) {
                $problemas[] = ['FUERA_DE_UBICACION', $lugar['ubicacion']
                    ? sprintf('Está a %s de %s; debe estar a menos de %d m.',
                        ServicioValidacionGeocerca::describirDistancia($lugar['distancia']), $lugar['ubicacion']->nombre, $lugar['ubicacion']->radio_metro)
                    : 'No tiene ubicaciones autorizadas para checar. Avise a su supervisor.'];
            }
        }

        if (! in_array($tipo, $siguientes, true)) {
            $problemas[] = ['SECUENCIA_INVALIDA', $ultimo
                ? sprintf('Ya registró su %s a las %s.', $this->etiquetaTipo($ultimo->tipo), $ultimo->fecha_hora_evento->setTimezone($empleado->empresa->zona_horaria)->format('H:i'))
                : 'Primero debe registrar su entrada.'];
        }

        return $problemas;
    }

    /** @return list<array{0: string, 1: string}> */
    private function validarFueraLinea(PoliticaEfectiva $politica, ?CarbonImmutable $dispositivo, CarbonImmutable $ahora): array
    {
        $problemas = [];

        if (! $politica->reglas['permite_fuera_linea']) {
            $problemas[] = ['FUERA_LINEA_NO_PERMITIDO', 'Su política no permite checar sin conexión.'];
        }

        if ($dispositivo && $dispositivo->greaterThan($ahora->addMinutes(self::MINUTOS_RELOJ_ADELANTADO))) {
            $problemas[] = ['RELOJ_ADELANTADO', 'La hora del teléfono está adelantada respecto al servidor.'];
        }

        if ($dispositivo && $dispositivo->diffInHours($ahora) > self::HORAS_SINCRONIZACION) {
            $problemas[] = ['SINCRONIZACION_TARDIA', 'La checada se envió más de '.self::HORAS_SINCRONIZACION.' horas después.'];
        }

        return $problemas;
    }

    /**
     * Último evento válido de la jornada en curso y qué tipos pueden seguir.
     *
     * @return array{0: ?EventoAsistencia, 1: list<string>}
     */
    public function secuencia(Empleado $empleado, CarbonImmutable $momento, PoliticaEfectiva $politica): array
    {
        $ultimo = $empleado->eventosAsistencia()
            ->validos()
            ->where('fecha_hora_evento', '<=', $momento)
            ->where('fecha_hora_evento', '>=', $momento->subHours(self::HORAS_JORNADA))
            ->orderByDesc('fecha_hora_evento')
            ->orderByDesc('id')
            ->first();

        $comida = in_array($politica->reglas['modalidad_comida'], self::MODALIDADES_CON_CHECADA, true);

        $siguientes = match ($ultimo?->tipo) {
            null, EventoAsistencia::SALIDA => [EventoAsistencia::ENTRADA],
            EventoAsistencia::ENTRADA => $comida ? [EventoAsistencia::SALIDA, EventoAsistencia::SALIDA_COMIDA] : [EventoAsistencia::SALIDA],
            EventoAsistencia::SALIDA_COMIDA => [EventoAsistencia::REGRESO_COMIDA],
            EventoAsistencia::REGRESO_COMIDA => [EventoAsistencia::SALIDA],
        };

        return [$ultimo, $siguientes];
    }

    /**
     * Lo que la app necesita para la pantalla de inicio: jornada de hoy, reglas, checadas y qué sigue.
     */
    public function estado(Empleado $empleado): array
    {
        $empresa = $empleado->empresa;
        $ahora = CarbonImmutable::now('UTC');
        $hoy = $ahora->setTimezone($empresa->zona_horaria);
        $politica = $this->resolvedor->resolver($empleado, $hoy->toDateString());
        [$ultimo, $siguientes] = $this->secuencia($empleado, $ahora, $politica);

        // Checadas de hoy y, si sigue abierta, las de la jornada que empezó ayer (turno nocturno).
        $desde = $hoy->startOfDay()->utc();
        if ($ultimo && $ultimo->tipo !== EventoAsistencia::SALIDA) {
            $entrada = $empleado->eventosAsistencia()->validos()
                ->where('tipo', EventoAsistencia::ENTRADA)
                ->where('fecha_hora_evento', '<=', $ultimo->fecha_hora_evento)
                ->latest('fecha_hora_evento')
                ->value('fecha_hora_evento');
            $desde = $entrada ? min($desde, CarbonImmutable::parse($entrada, 'UTC')) : $desde;
        }

        $eventos = $empleado->eventosAsistencia()
            ->where('fecha_hora_evento', '>=', $desde)
            ->whereIn('estatus', [...EventoAsistencia::VALIDOS, EventoAsistencia::RECHAZADO])
            ->orderBy('fecha_hora_evento')
            ->get();

        return [
            'estado' => match ($ultimo?->tipo) {
                null => 'sin_entrada',
                EventoAsistencia::SALIDA => 'jornada_terminada',
                EventoAsistencia::SALIDA_COMIDA => 'en_comida',
                default => 'trabajando',
            },
            'siguientes' => $siguientes,
            'jornada' => $this->calendario->jornada($empleado, $hoy->toDateString()),
            'politica' => $politica,
            'eventos' => $eventos,
        ];
    }

    /**
     * Checada capturada por recursos humanos (olvido, falla del teléfono). Si reemplaza otra, la anula.
     *
     * @param  array{tipo: string, fecha_hora: string, motivo: string, reemplaza_id?: ?int}  $datos  fecha_hora en hora local de la empresa
     */
    public function registrarManual(Empresa $empresa, Empleado $empleado, array $datos, Usuario $usuario): EventoAsistencia
    {
        $momento = CarbonImmutable::parse($datos['fecha_hora'], $empresa->zona_horaria)->utc();

        if ($momento->isFuture()) {
            throw new ErrorNegocio('FECHA_FUTURA', 'No se pueden registrar checadas en el futuro.', 422);
        }

        $fecha = $momento->setTimezone($empresa->zona_horaria)->toDateString();
        if ($fecha < $empleado->fecha_alta->toDateString() || ($empleado->fecha_baja && $fecha > $empleado->fecha_baja->toDateString())) {
            throw new ErrorNegocio('EMPLEADO_INACTIVO', 'El empleado no estaba dado de alta en esa fecha.', 422);
        }

        [$evento, $original] = DB::transaction(function () use ($empresa, $empleado, $datos, $usuario, $momento) {
            $original = null;

            if ($reemplaza = $datos['reemplaza_id'] ?? null) {
                $original = $empleado->eventosAsistencia()->lockForUpdate()->findOrFail($reemplaza);
                $this->marcarAnulado($original, 'Reemplazada por corrección: '.$datos['motivo'], $usuario);
            }

            return [EventoAsistencia::create([
                'empresa_id' => $empresa->id,
                'empleado_id' => $empleado->id,
                'tipo' => $datos['tipo'],
                'metodo' => EventoAsistencia::ORIGEN_MANUAL,
                'origen' => EventoAsistencia::ORIGEN_MANUAL,
                'fecha_hora_evento' => $momento,
                'fecha_hora_recepcion' => CarbonImmutable::now('UTC'),
                'estatus' => EventoAsistencia::ACEPTADO,
                'motivo' => $datos['motivo'],
                'clave_idempotencia' => (string) Str::uuid(),
                'evento_origen_id' => $original?->id,
                'creado_por' => $usuario->id,
            ]), $original];
        });

        if ($original) {
            $this->calculo->recalcularPorEvento($original);
        }
        $this->calculo->recalcularPorEvento($evento);

        return $evento;
    }

    /** Decide una checada pendiente de revisión. */
    public function revisar(EventoAsistencia $evento, bool $aceptar, ?string $comentario, Usuario $usuario): EventoAsistencia
    {
        if ($evento->estatus !== EventoAsistencia::PENDIENTE) {
            throw new ErrorNegocio('EVENTO_NO_PENDIENTE', 'La checada ya no está pendiente de revisión.', 422);
        }

        $evento->update([
            'estatus' => $aceptar ? EventoAsistencia::ACEPTADO : EventoAsistencia::RECHAZADO,
            'revisado_por' => $usuario->id,
            'fecha_revision' => CarbonImmutable::now('UTC'),
            'comentario_revision' => $comentario,
        ]);

        $this->calculo->recalcularPorEvento($evento);

        return $evento;
    }

    /** Invalida una checada (no se borra: queda con su motivo). */
    public function anular(EventoAsistencia $evento, string $motivo, Usuario $usuario): EventoAsistencia
    {
        $this->marcarAnulado($evento, $motivo, $usuario);
        $this->calculo->recalcularPorEvento($evento);

        return $evento;
    }

    private function marcarAnulado(EventoAsistencia $evento, string $motivo, Usuario $usuario): void
    {
        if (! in_array($evento->estatus, EventoAsistencia::VALIDOS, true)) {
            throw new ErrorNegocio('EVENTO_NO_ANULABLE', 'Sólo se pueden anular checadas aceptadas o pendientes.', 422);
        }

        $evento->update([
            'estatus' => EventoAsistencia::ANULADO,
            'revisado_por' => $usuario->id,
            'fecha_revision' => CarbonImmutable::now('UTC'),
            'comentario_revision' => $motivo,
        ]);
    }

    public function etiquetaTipo(string $tipo): string
    {
        return [
            EventoAsistencia::ENTRADA => 'entrada',
            EventoAsistencia::SALIDA => 'salida',
            EventoAsistencia::SALIDA_COMIDA => 'salida a comer',
            EventoAsistencia::REGRESO_COMIDA => 'regreso de comer',
        ][$tipo] ?? $tipo;
    }
}
