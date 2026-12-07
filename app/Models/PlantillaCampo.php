<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Campo configurable de plantilla. `nivel_extraccion` decide dónde vive el dato:
 *  - 'columna' → columna canónica de `atenciones`
 *  - 'json'    → atenciones.valores (grupos pequeños, indexables con columnas generadas)
 *  - 'detalle' → filas en `atencion_detalles` bajo `grupo_clave`
 */
class PlantillaCampo extends Model
{
    protected $table = 'plantilla_campos';

    public const TIPOS = [
        'text', 'textarea', 'number', 'date', 'time', 'select', 'multiselect',
        'checkbox', 'radio', 'imagen', 'archivo', 'firma', 'profesional',
        'diagnostico', 'medicamento', 'procedimiento', 'escala', 'checklist',
    ];

    protected $fillable = [
        'id_plantilla_version', 'id_seccion', 'clave', 'label', 'tipo',
        'nivel_extraccion', 'grupo_clave', 'opciones', 'validaciones',
        'valor_defecto', 'obligatorio', 'obligatorio_si', 'visible_si',
        'ayuda', 'orden',
    ];

    protected $casts = [
        'opciones' => 'array',
        'validaciones' => 'array',
        'valor_defecto' => 'array',
        'obligatorio_si' => 'array',
        'visible_si' => 'array',
        'obligatorio' => 'boolean',
    ];
}
