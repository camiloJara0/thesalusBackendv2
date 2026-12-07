<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlantillaVersion extends Model
{
    protected $table = 'plantilla_versiones';

    protected $fillable = [
        'id_plantilla', 'id_version_origen', 'version', 'vigencia_desde', 'vigencia_hasta', 'cambios', 'estado',
    ];

    protected $casts = [
        'vigencia_desde' => 'datetime',
        'vigencia_hasta' => 'datetime',
    ];

    public function plantilla()
    {
        return $this->belongsTo(Plantilla::class, 'id_plantilla');
    }

    public function secciones()
    {
        return $this->hasMany(PlantillaSeccion::class, 'id_plantilla_version')->orderBy('orden');
    }

    public function campos()
    {
        return $this->hasMany(PlantillaCampo::class, 'id_plantilla_version');
    }
}
