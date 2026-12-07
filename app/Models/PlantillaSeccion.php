<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlantillaSeccion extends Model
{
    protected $table = 'plantilla_secciones';

    protected $fillable = [
        'id_plantilla_version', 'clave', 'nombre', 'orden', 'requerida', 'visible_si',
    ];

    protected $casts = [
        'visible_si' => 'array',
        'requerida' => 'boolean',
    ];

    public function campos()
    {
        return $this->hasMany(PlantillaCampo::class, 'id_seccion')->orderBy('orden');
    }
}
