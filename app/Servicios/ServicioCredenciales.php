<?php

namespace App\Servicios;

use App\Enums\TipoUsuario;
use App\Exceptions\ErrorNegocio;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\LoteCredenciales;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Códigos de acceso y contraseñas de empleados para la app y la web.
 * Código = {clave empresa}-{número de empleado}: único global y estable (ambas partes son inmutables).
 */
class ServicioCredenciales
{
    /** Horas que se pueden descargar las contraseñas de un lote. */
    public const HORAS_DISPONIBLE = 48;

    private const DISCO = 'local';

    public function __construct(
        private readonly GeneradorContrasena $generador,
        private readonly ServicioAuditoria $auditoria,
    ) {}

    public static function codigoAcceso(Empresa $empresa, Empleado $empleado): string
    {
        return Str::upper("{$empresa->clave}-{$empleado->numero_empleado}");
    }

    /**
     * Crea el usuario del empleado o restablece su contraseña. Cierra sesiones anteriores.
     *
     * @return array{codigo: string, contrasena: string}
     */
    public function generarParaEmpleado(Empleado $empleado, bool $requiereCambio, Usuario $registrador): array
    {
        if (! $empleado->estaEnAlta()) {
            throw new ErrorNegocio('EMPLEADO_DE_BAJA', 'No se generan credenciales para empleados dados de baja.', 422);
        }

        $empresa = $empleado->empresa;
        $codigo = self::codigoAcceso($empresa, $empleado);
        $contrasena = $this->generador->sencilla();

        DB::transaction(function () use ($empleado, $empresa, $codigo, $contrasena, $requiereCambio) {
            $usuario = $empleado->usuario;

            if ($usuario === null) {
                $usuario = Usuario::create([
                    'cuenta_id' => $empresa->cuenta_id,
                    'nombre' => $empleado->nombreCompleto(),
                    'codigo_acceso' => $codigo,
                    'contrasena' => $contrasena,
                    'tipo' => TipoUsuario::Empleado,
                    'debe_cambiar_contrasena' => $requiereCambio,
                ]);

                $usuario->empresas()->attach($empresa->id);
                $usuario->roles()->attach($this->rolEmpleado()->id, ['empresa_id' => $empresa->id]);
                $empleado->update(['usuario_id' => $usuario->id]);

                return;
            }

            $usuario->forceFill([
                'nombre' => $empleado->nombreCompleto(),
                'codigo_acceso' => $codigo,
                'contrasena' => $contrasena,
                'debe_cambiar_contrasena' => $requiereCambio,
                'activo' => true,
                'intento_fallido' => 0,
                'bloqueado_hasta' => null,
            ])->save();

            $usuario->tokens()->delete();
        });

        $this->auditoria->registrar('generar_credencial', $empleado, usuario: $registrador);

        return ['codigo' => $codigo, 'contrasena' => $contrasena];
    }

    /**
     * Empleados en alta que abarca un lote, ya filtrados por el ámbito de quien lo pide.
     *
     * @param  array{alcance: string, departamento_id?: int, empleado_ids?: list<int>}  $filtro
     */
    public function consultaDelFiltro(Empresa $empresa, array $filtro, ?array $departamentosPermitidos): Builder
    {
        return $empresa->empleados()->getQuery()
            ->enAlta()
            ->when($filtro['alcance'] === 'sin_credencial', fn ($q) => $q->whereNull('usuario_id'))
            ->when($filtro['alcance'] === 'departamento', fn ($q) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->where('departamento_id', $filtro['departamento_id'])))
            ->when($filtro['alcance'] === 'empleados', fn ($q) => $q->whereIn('id', $filtro['empleado_ids']))
            ->when($departamentosPermitidos !== null, fn ($q) => $q
                ->whereHas('asignacionVigente', fn ($a) => $a->whereIn('departamento_id', $departamentosPermitidos)))
            ->with(['empresa', 'usuario', 'asignacionVigente.departamento', 'asignacionVigente.puesto'])
            ->orderBy('numero_empleado');
    }

    /**
     * Procesa un lote (desde la cola). Guarda las contraseñas cifradas y por tiempo limitado.
     */
    public function procesarLote(LoteCredenciales $lote, ?array $departamentosPermitidos): void
    {
        $lote->update(['estatus' => LoteCredenciales::PROCESANDO]);
        $registrador = $lote->generador;
        $resultados = [];

        $this->consultaDelFiltro($lote->empresa, $lote->filtro, $departamentosPermitidos)
            ->chunkById(200, function ($empleados) use (&$resultados, $lote, $registrador) {
                foreach ($empleados as $empleado) {
                    $credencial = $this->generarParaEmpleado($empleado, $lote->requiere_cambio_contrasena, $registrador);

                    $resultados[] = [
                        'numero_empleado' => $empleado->numero_empleado,
                        'nombre' => $empleado->nombreCompleto(),
                        'departamento' => $empleado->asignacionVigente?->departamento?->nombre,
                        'puesto' => $empleado->asignacionVigente?->puesto?->nombre,
                        'codigo' => $credencial['codigo'],
                        'contrasena' => $credencial['contrasena'],
                    ];
                }
            });

        $ruta = 'credenciales/'.Str::uuid().'.dat';
        Storage::disk(self::DISCO)->put($ruta, Crypt::encryptString(json_encode($resultados)));

        $lote->update([
            'estatus' => LoteCredenciales::COMPLETADO,
            'total' => count($resultados),
            'archivo_ruta' => $ruta,
            'fecha_expiracion' => now()->addHours(self::HORAS_DISPONIBLE),
        ]);

        $this->auditoria->registrar('generar_lote_credenciales', $lote->empresa, valorNuevo: [
            'lote_id' => $lote->id,
            'filtro' => $lote->filtro,
            'total' => count($resultados),
        ], usuario: $registrador);
    }

    /**
     * @return list<array{numero_empleado: string, nombre: string, departamento: ?string, puesto: ?string, codigo: string, contrasena: string}>
     */
    public function resultados(LoteCredenciales $lote): array
    {
        if (! $lote->disponible()) {
            throw new ErrorNegocio(
                'LOTE_NO_DISPONIBLE',
                'Las contraseñas de este lote ya no están disponibles (expiran a las '.self::HORAS_DISPONIBLE.' horas). Genere un lote nuevo.',
                410,
            );
        }

        return json_decode(Crypt::decryptString(Storage::disk(self::DISCO)->get($lote->archivo_ruta)), true);
    }

    /** Borra las contraseñas de los lotes vencidos. Devuelve cuántos se purgaron. */
    public function purgarVencidos(): int
    {
        $vencidos = LoteCredenciales::whereNotNull('archivo_ruta')->where('fecha_expiracion', '<=', now())->get();

        foreach ($vencidos as $lote) {
            Storage::disk(self::DISCO)->delete($lote->archivo_ruta);
            $lote->update(['archivo_ruta' => null]);
        }

        return $vencidos->count();
    }

    private function rolEmpleado(): Rol
    {
        return Rol::whereNull('cuenta_id')->where('clave', 'empleado')->firstOrFail();
    }
}
