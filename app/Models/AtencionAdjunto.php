<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Metadatos de imágenes/archivos clínicos. La ruta es la clave del objeto
 * en S3 (Storage::disk('s3')); el binario nunca vive en la base de datos.
 */
class AtencionAdjunto extends Model
{
    protected $fillable = [
        'id_atencion', 'id_campo', 'tipo', 'ruta', 'nombre_original',
        'mime', 'tamano_bytes', 'orden', 'descripcion',
    ];
}
