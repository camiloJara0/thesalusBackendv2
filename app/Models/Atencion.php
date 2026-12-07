<?php

namespace App\Models;

use App\Support\Acceso;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Atención clínica: espina del modelo híbrido (UNA fila por encuentro).
 * Conserva `id_analisis` (origen legacy) durante la coexistencia.
 */
class Atencion extends Model
{
    use SoftDeletes;

    protected $table = 'atenciones';

    protected $fillable = [
        'id_analisis', 'id_historia', 'id_paciente', 'id_profesional', 'id_servicio',
        'id_plantilla_version', 'id_cita', 'fecha_atencion', 'hora_atencion',
        'motivo', 'analisis', 'observacion', 'tratamiento', 'sesion', 'evolucion', 'resumen',
        'valores', 'estado', 'firma_atencion', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'valores' => 'array',
        'fecha_atencion' => 'date:Y-m-d',
    ];

    public function paciente()
    {
        return $this->belongsTo(Paciente::class, 'id_paciente');
    }

    public function historia()
    {
        return $this->belongsTo(Historia_Clinica::class, 'id_historia');
    }

    public function profesional()
    {
        return $this->belongsTo(Profesional::class, 'id_profesional');
    }

    public function servicioClinico()
    {
        return $this->belongsTo(ServicioClinico::class, 'id_servicio');
    }

    public function plantillaVersion()
    {
        return $this->belongsTo(PlantillaVersion::class, 'id_plantilla_version');
    }

    public function detalles()
    {
        return $this->hasMany(AtencionDetalle::class, 'id_atencion');
    }

    public function adjuntos()
    {
        return $this->hasMany(AtencionAdjunto::class, 'id_atencion');
    }

    public function revisiones()
    {
        return $this->hasMany(AtencionRevision::class, 'id_atencion');
    }

    /** Alcance de acceso equivalente a Acceso::scopeAnalisis, sobre la espina nueva. */
    public function scopeConAcceso($query)
    {
        if (Acceso::puedeVerTodosPacientes()) {
            return $query;
        }

        $idMedico = Acceso::idProfesional();

        if ($idMedico === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('paciente.citas', function ($q) use ($idMedico) {
            $q->where('id_medico', $idMedico);
        });
    }
}
