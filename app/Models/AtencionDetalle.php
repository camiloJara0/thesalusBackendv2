<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fila de detalle TIPADA de una atención (grupos N-M):
 * actividades de enfermería, medicamentos, procedimientos, etc.
 */
class AtencionDetalle extends Model
{
    protected $fillable = [
        'id_atencion', 'grupo', 'clave', 'orden',
        'texto', 'texto_largo', 'numero', 'fecha', 'hora', 'booleano',
        'codigo_cie10', 'referencia_id', 'extras',
    ];

    protected $casts = [
        'extras' => 'array',
        'booleano' => 'boolean',
    ];
}
