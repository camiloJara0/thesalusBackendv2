<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePacienteRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'info_usuario.name' => 'required|string|max:255',
            'info_usuario.No_document' => 'required|integer',
            // Paridad con el registro rápido: contacto y datos clínicos
            // opcionales (columnas de informacion_users nullable)
            'info_usuario.type_doc' => 'nullable|string|max:50',
            'info_usuario.celular' => 'nullable|string|max:20',
            'info_usuario.telefono' => 'nullable|string|max:20',
            'info_usuario.nacimiento' => 'nullable|date',
            'info_usuario.direccion' => 'nullable|string|max:255',
            'info_usuario.municipio' => 'nullable|string|max:100',
            'info_usuario.departamento' => 'nullable|string|max:100',
            'info_usuario.barrio' => 'nullable|string|max:100',
            'info_usuario.zona' => 'nullable|string|max:50',
            'id' => 'required|exists:pacientes,id',
            'id_eps' => 'required|exists:eps,id',
            'genero' => 'nullable|string|max:50',
            'sexo' => 'nullable|string|max:50',
            'regimen' => 'nullable|string|max:50',
            'vulnerabilidad' => 'nullable|string|max:255',
            'estado' => 'required|boolean',
        ];
    }

    public function messages()
    {
        return [
            'info_usuario.name.required' => 'El nombre del paciente es obligatorio.',
            'info_usuario.No_document.required' => 'El número de documento es obligatorio.',
            'id.required' => 'El ID del paciente es obligatorio.',
            'id.exists' => 'El paciente no existe.',
            'id_eps.required' => 'La EPS es obligatoria.',
            'estado.required' => 'El estado es obligatorio.',
        ];
    }
}
