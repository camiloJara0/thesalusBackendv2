<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plantilla extends Model
{
    protected $fillable = ['codigo', 'nombre', 'descripcion'];

    public function versiones()
    {
        return $this->hasMany(PlantillaVersion::class, 'id_plantilla');
    }

    public function versionActual()
    {
        // La versión "actual" es la última DISEÑADA (los clones propios de un
        // servicio se consultan vía servicios.id_plantilla_version_actual)
        return $this->hasOne(PlantillaVersion::class, 'id_plantilla')
            ->whereNull('id_version_origen')
            ->orderByDesc('version');
    }
}
