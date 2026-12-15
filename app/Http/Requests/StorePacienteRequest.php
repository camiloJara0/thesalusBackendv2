<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePacienteRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            // Registro rápido (Bahmni-style): obligatorios solo nombre,
            // documento y EPS. Contacto y resto son opcionales (columnas de
            // informacion_users nullable; type_doc tiene valor por defecto).
            'info_usuario.name' => 'required|string|max:255',
            'info_usuario.No_document' => 'required|integer',
            'info_usuario.type_doc' => 'nullable|string|max:50',
            'info_usuario.celular' => 'nullable|string|max:20',
            'info_usuario.telefono' => 'nullable|string|max:20',
            'info_usuario.nacimiento' => 'nullable|date',
            'info_usuario.direccion' => 'nullable|string|max:255',
            'info_usuario.municipio' => 'nullable|string|max:100',
            'info_usuario.departamento' => 'nullable|string|max:100',
            'info_usuario.barrio' => 'nullable|string|max:100',
            'info_usuario.zona' => 'nullable|string|max:50',
            'id_eps' => 'required|exists:eps,id',
            'genero' => 'nullable|string|max:50',
            'sexo' => 'nullable|string|max:50',
            'regimen' => 'nullable|string|max:50',
            'vulnerabilidad' => 'nullable|string|max:255',
        ];
    }

    public function messages()
    {
        return [
            'info_usuario.name.required' => 'El nombre del paciente es obligatorio.',
            'info_usuario.No_document.required' => 'El número de documento es obligatorio.',
            'id_eps.required' => 'La EPS es obligatoria.',
            'id_eps.exists' => 'La EPS seleccionada no es válida.',
        ];
    }
}
