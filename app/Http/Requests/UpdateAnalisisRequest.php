<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAnalisisRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'id' => 'required|exists:analises,id',
            'analisis' => 'nullable|string',
            'observacion' => 'nullable|string',
            'motivo' => 'nullable|string',
            'tipoAnalisis' => 'nullable|string|max:100',
            'tratamiento' => 'nullable|string',
            // Actualización extendida (campos propios de la plantilla): el
            // JSON de atenciones.valores y el examen físico editable
            'valores_plantilla' => 'nullable|array',
            'valores_plantilla.*' => 'nullable',
            'ExamenFisico' => 'nullable|array',
            'ExamenFisico.peso' => 'nullable|numeric',
            'ExamenFisico.altura' => 'nullable|numeric',
            'ExamenFisico.otros' => 'nullable|string|max:1000',
            'ExamenFisico.signosVitales' => 'nullable|array',
        ];
    }

    public function messages()
    {
        return [
            'id.required' => 'El ID del análisis es obligatorio.',
            'id.exists' => 'El análisis no existe.',
        ];
    }
}
