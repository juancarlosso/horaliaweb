<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmpresaDocumento extends Model
{
    protected $table = 'empresa_documentos';

    protected $fillable = ['tipo', 'ruta_privada', 'nombre_original', 'cargado_por'];
}
