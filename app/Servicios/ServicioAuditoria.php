<?php

namespace App\Servicios;

use App\Http\Middleware\AccesoEmpresa;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class ServicioAuditoria
{
    public function __construct(private readonly Request $request) {}

    /**
     * Registra una acción en la bitácora. Si no se indica usuario se toma el autenticado.
     * En modo soporte no se escribe nada: esas consultas se auditan en accesos_soporte (plataforma).
     */
    public function registrar(
        string $accion,
        ?Model $entidad = null,
        ?array $valorAnterior = null,
        ?array $valorNuevo = null,
        ?string $motivo = null,
        ?Usuario $usuario = null,
    ): ?Auditoria {
        if ($this->request->attributes->get(AccesoEmpresa::MODO_SOPORTE)) {
            return null;
        }

        $usuario ??= $this->request->user();

        return Auditoria::create([
            'usuario_id' => $usuario?->getKey(),
            'cuenta_id' => $entidad?->getAttribute('cuenta_id') ?? $usuario?->cuenta_id,
            'empresa_id' => $entidad instanceof Empresa ? $entidad->getKey() : $entidad?->getAttribute('empresa_id'),
            'accion' => $accion,
            'entidad' => $entidad?->getTable(),
            'entidad_id' => $entidad?->getKey(),
            'valor_anterior' => $valorAnterior,
            'valor_nuevo' => $valorNuevo,
            'motivo' => $motivo,
            'ip' => $this->request->ip(),
            'agente_usuario' => substr((string) $this->request->userAgent(), 0, 255) ?: null,
        ]);
    }
}
