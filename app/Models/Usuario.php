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
use Laravel\Sanctum\PersonalAccessToken;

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

    /** Sesión de soporte vigente (administrador del sistema), resuelta una vez por petición. */
    private SesionSoporte|false|null $sesionSoporte = null;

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

    /** Su correo o, si es un empleado que entra con código de acceso, el de su expediente. */
    public function routeNotificationForMail(): ?string
    {
        return $this->correo ?: $this->empleado?->correo;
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

    /** Ventana de soporte abierta por este administrador del sistema (null si no hay o ya venció). */
    public function sesionSoporteVigente(): ?SesionSoporte
    {
        if (! $this->esAdministradorSistema()) {
            return null;
        }

        if ($this->sesionSoporte === null) {
            $this->sesionSoporte = SesionSoporte::vigentes()->delAcceso($this)->latest('fecha_inicio')->first() ?? false;
        }

        return $this->sesionSoporte ?: null;
    }

    /** Token de la petición actual (null en pruebas con Sanctum::actingAs o fuera de una petición). */
    public function idTokenActual(): ?int
    {
        $token = $this->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getKey() : null;

        // Sanctum::actingAs usa un token simulado sin id (getKey() devuelve false).
        return is_int($id) ? $id : null;
    }

    /** Olvida lo resuelto en esta petición (al abrir o cerrar una sesión de soporte). */
    public function olvidarAccesos(): void
    {
        $this->sesionSoporte = null;
        $this->idsEmpresasAccesibles = null;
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
     * Empresas que el usuario puede consultar u operar. El administrador del sistema no entra a los datos de
     * los clientes: sólo, en sólo lectura, a las empresas de la cuenta de su sesión de soporte vigente.
     */
    public function empresasAccesibles(): Builder
    {
        return match ($this->tipo) {
            TipoUsuario::Sistema => ($sesion = $this->sesionSoporteVigente())
                ? Empresa::query()->where('cuenta_id', $sesion->cuenta_id)
                : Empresa::query()->whereRaw('1 = 0'),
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

        // Permisos de plataforma sí; dentro de una empresa cliente, sólo consultar y sólo en modo soporte.
        if ($this->esAdministradorSistema()) {
            return $empresa === null || ($this->puedeAccederEmpresa($empresa) && str_ends_with($clave, '.ver'));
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
