<?php

namespace App\Models;

use App\Enums\TipoUsuario;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\EliminacionLogica;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    use Auditable, EliminacionLogica, HasApiTokens, HasFactory, Notifiable;

    const CREATED_AT = 'fecha_creacion';

    const UPDATED_AT = 'fecha_actualizacion';

    protected $table = 'usuarios';

    protected $attributes = [
        'activo' => true,
        'debe_cambiar_contrasena' => false,
        'intento_fallido' => 0,
    ];

    protected $authPasswordName = 'contrasena';

    protected $rememberTokenName = 'token_recordar';

    protected $fillable = [
        'cuenta_id',
        'nombre',
        'correo',
        'codigo_acceso',
        'contrasena',
        'tipo',
        'debe_cambiar_contrasena',
        'activo',
    ];

    protected $hidden = [
        'contrasena',
        'token_recordar',
    ];

    /** @var array<int|string, list<string>> Permisos ya resueltos por empresa durante la petición. */
    private array $permisosResueltos = [];

    /** @var list<int>|null */
    private ?array $idsEmpresasAccesibles = null;

    /** @var array<int, list<int>|null> */
    private array $departamentosResueltos = [];

    protected function casts(): array
    {
        return [
            'contrasena' => 'hashed',
            'tipo' => TipoUsuario::class,
            'debe_cambiar_contrasena' => 'boolean',
            'activo' => 'boolean',
            'bloqueado_hasta' => 'datetime',
            'ultimo_acceso' => 'datetime',
        ];
    }

    public function camposNoAuditables(): array
    {
        return ['ultimo_acceso', 'intento_fallido', 'bloqueado_hasta', 'token_recordar'];
    }

    public function routeNotificationForMail(): ?string
    {
        return $this->correo;
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'usuarios_empresas', 'usuario_id', 'empresa_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Rol::class, 'usuarios_roles', 'usuario_id', 'rol_id')
            ->withPivot('empresa_id');
    }

    public function ambitos(): HasMany
    {
        return $this->hasMany(UsuarioAmbito::class);
    }

    public function empleado(): HasOne
    {
        return $this->hasOne(Empleado::class);
    }

    /**
     * Departamentos que el usuario puede ver en la empresa. null = sin restricción (toda la empresa).
     * Una división en el ámbito incluye todos sus departamentos.
     *
     * @return list<int>|null
     */
    public function departamentosPermitidos(int $empresaId): ?array
    {
        if ($this->esAdministradorSistema() || $this->esAdministradorCuenta()) {
            return null;
        }

        if (array_key_exists($empresaId, $this->departamentosResueltos)) {
            return $this->departamentosResueltos[$empresaId];
        }

        $ambitos = $this->ambitos()->where('empresa_id', $empresaId)->get();

        if ($ambitos->isEmpty()) {
            return $this->departamentosResueltos[$empresaId] = null;
        }

        $divisiones = $ambitos->where('tipo', UsuarioAmbito::DIVISION)->pluck('referencia_id');
        $departamentos = $ambitos->where('tipo', UsuarioAmbito::DEPARTAMENTO)->pluck('referencia_id');

        if ($divisiones->isNotEmpty()) {
            $departamentos = $departamentos->merge(
                Departamento::where('empresa_id', $empresaId)->whereIn('division_id', $divisiones)->pluck('id'),
            );
        }

        return $this->departamentosResueltos[$empresaId] = $departamentos->unique()->values()->all();
    }

    public function esAdministradorSistema(): bool
    {
        return $this->tipo === TipoUsuario::Sistema;
    }

    public function esAdministradorCuenta(): bool
    {
        return $this->tipo === TipoUsuario::Cuenta;
    }

    public function estaBloqueado(): bool
    {
        return $this->bloqueado_hasta !== null && $this->bloqueado_hasta->isFuture();
    }

    /**
     * Empresas que el usuario puede consultar u operar.
     */
    public function empresasAccesibles(): Builder
    {
        return match ($this->tipo) {
            TipoUsuario::Sistema => Empresa::query(),
            TipoUsuario::Cuenta => Empresa::query()->where('cuenta_id', $this->cuenta_id),
            default => Empresa::query()
                ->where('cuenta_id', $this->cuenta_id)
                ->whereIn('id', fn ($q) => $q->select('empresa_id')
                    ->from('usuarios_empresas')
                    ->where('usuario_id', $this->getKey())),
        };
    }

    public function puedeAccederEmpresa(Empresa|int $empresa): bool
    {
        if ($this->esAdministradorSistema()) {
            return true;
        }

        $this->idsEmpresasAccesibles ??= $this->empresasAccesibles()->pluck('id')->all();

        $id = $empresa instanceof Empresa ? $empresa->getKey() : $empresa;

        return in_array($id, $this->idsEmpresasAccesibles, true);
    }

    /**
     * Valida un permiso (p. ej. "empleados.crear"). Sin empresa sólo cuentan los roles
     * asignados a nivel cuenta; con empresa, además los roles de esa empresa.
     */
    public function tienePermiso(string $clave, Empresa|int|null $empresa = null): bool
    {
        if (! $this->activo) {
            return false;
        }

        if ($this->esAdministradorSistema()) {
            return true;
        }

        if ($empresa !== null && ! $this->puedeAccederEmpresa($empresa)) {
            return false;
        }

        if ($this->esAdministradorCuenta()) {
            return true;
        }

        $empresaId = $empresa instanceof Empresa ? $empresa->getKey() : $empresa;

        return in_array($clave, $this->permisosEn($empresaId), true);
    }

    /**
     * @return list<string>
     */
    public function permisosEn(?int $empresaId): array
    {
        return $this->permisosResueltos[$empresaId ?? 'cuenta'] ??= Permiso::query()
            ->join('roles_permisos', 'roles_permisos.permiso_id', '=', 'permisos.id')
            ->join('usuarios_roles', 'usuarios_roles.rol_id', '=', 'roles_permisos.rol_id')
            ->where('usuarios_roles.usuario_id', $this->getKey())
            ->where(fn ($q) => $q->whereNull('usuarios_roles.empresa_id')
                ->when($empresaId, fn ($q) => $q->orWhere('usuarios_roles.empresa_id', $empresaId)))
            ->distinct()
            ->orderBy('permisos.clave')
            ->pluck('permisos.clave')
            ->all();
    }
}
