<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Restringe a un usuario a ciertas divisiones o departamentos de una empresa.
 * Sin registros para la empresa = ve toda la empresa.
 */
class UsuarioAmbito extends Model
{
    public const DIVISION = 'division';

    public const DEPARTAMENTO = 'departamento';

    public $timestamps = false;

    protected $table = 'usuarios_ambitos';

    protected $fillable = ['usuario_id', 'empresa_id', 'tipo', 'referencia_id'];
}
