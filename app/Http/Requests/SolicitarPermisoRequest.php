<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SolicitarPermisoRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'id_seccion' => 'required|exists:secciones,id',
        ];
    }

    public function messages()
    {
        return [
            'id_seccion.required' => 'La sección es obligatoria.',
            'id_seccion.exists' => 'La sección seleccionada no es válida.',
        ];
    }
}
