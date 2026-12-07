<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Idempotencia del ETL: id_analisis → id_atencion + checksum de conciliación. */
class MigracionLog extends Model
{
    public $timestamps = false;

    protected $table = 'migracion_log';

    protected $fillable = ['id_analisis', 'id_atencion', 'checksum', 'created_at'];
}
