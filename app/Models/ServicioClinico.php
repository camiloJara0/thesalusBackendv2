<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de servicios clínicos (evolución de la tabla legacy `servicio`).
 * `id_servicio_legacy` mantiene la trazabilidad con la tabla original.
 */
class ServicioClinico extends Model
{
    protected $table = 'servicios';

    protected $fillable = [
        'codigo', 'nombre', 'id_plantilla_version_actual', 'id_servicio_legacy', 'estado',
    ];

    public function plantillaVersion()
    {
        return $this->belongsTo(PlantillaVersion::class, 'id_plantilla_version_actual');
    }

    public function atenciones()
    {
        return $this->hasMany(Atencion::class, 'id_servicio');
    }
}
