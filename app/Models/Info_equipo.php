<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Info_equipo extends Model
{
    use HasFactory;

    protected $fillable = [
        'serial',
        'marca',
        'modelo',
        'registro_sanitario',
        'tipo_equipo_id',
        'inventario_id',
        'url_hoja_vida'
    ];
}
