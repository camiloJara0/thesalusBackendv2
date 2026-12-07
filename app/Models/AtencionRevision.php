<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Auditoría de cambios estructurada (diff JSON por campo). */
class AtencionRevision extends Model
{
    public $timestamps = false;

    protected $table = 'atencion_revisiones';

    protected $fillable = ['id_atencion', 'user_id', 'ip', 'motivo', 'cambios', 'created_at'];

    protected $casts = [
        'cambios' => 'array',
        'created_at' => 'datetime',
    ];
}
