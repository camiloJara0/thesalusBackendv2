<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * FECHA/HORA DEL REGISTRO — modelo actual (tabla atenciones) primero.
 *
 * Los registros del motor de plantillas guardan la fecha/hora EDITADA por el
 * profesional en `atenciones.valores` (JSON). El modelo anterior no soporta
 * estos campos, así que los PDFs de Evolución, Medicina, Fórmula (medicamentos)
 * y Trabajo Social deben preferir la fecha del registro de la atención y solo
 * hacer fallback a `created_at` para registros legacy.
 *
 * Espejo del helper del frontend `composables/Formulario/FormatearFecha.js`.
 */
class FechaRegistro
{
    /** Claves canónicas por plantilla (orden de prioridad). */
    private const CANONICAS = [
        ['fecha' => 'fecha_registro', 'hora' => 'hora_registro'],       // Evolución / Medicina / Trabajo Social / Fórmula
        ['fecha' => 'fecha_cuidado', 'hora' => 'hora_cuidado'],         // Cuidado del Paciente
        ['fecha' => 'fecha_valoracion', 'hora' => 'hora_valoracion'],   // Valoración de Heridas
    ];

    /**
     * Fecha/hora del registro capturada en la atención asociada al análisis.
     *
     * @param  int|null  $analisisId
     * @return array{fecha: string, hora: string|null}|null  null si el registro
     *                                                       no proviene del motor (legacy) o no trae fecha editable
     */
    public static function deAtencion($analisisId): ?array
    {
        if (empty($analisisId)) {
            return null;
        }

        $atencion = DB::table('atenciones')->where('id_analisis', $analisisId)->first();

        if (!$atencion) {
            return null;
        }

        $valores = json_decode($atencion->valores ?? 'null', true) ?: [];

        foreach (self::CANONICAS as $clave) {
            if (!empty($valores[$clave['fecha']])) {
                return [
                    'fecha' => (string) $valores[$clave['fecha']],
                    'hora' => !empty($valores[$clave['hora']]) ? (string) $valores[$clave['hora']] : null,
                ];
            }
        }

        return null;
    }
}
