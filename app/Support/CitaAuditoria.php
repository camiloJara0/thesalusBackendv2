<?php

namespace App\Support;

use App\Models\Cita;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Registro transversal de auditoria de citas (cita_auditorias).
 * Nunca lanza excepciones: la auditoria jamas interrumpe la operacion.
 */
class CitaAuditoria
{
    /**
     * Registrar un evento de auditoria sobre una cita existente.
     *
     * @param  Cita|int|null  $cita   Modelo o id de la cita
     * @param  string         $accion creada | editada | cancelada | realizada
     * @param  string|null    $estadoAnterior
     * @param  string|null    $estadoNuevo
     * @param  string|null    $detalle  motivo de edicion/cancelacion u observacion
     */
    public static function registrar($cita, string $accion, ?string $estadoAnterior = null, ?string $estadoNuevo = null, ?string $detalle = null): void
    {
        try {
            $idCita = $cita instanceof Cita ? $cita->id : $cita;
            if (!$idCita) {
                return;
            }

            $usuario = Auth::user();

            \App\Models\CitaAuditoria::create([
                'id_cita'         => $idCita,
                'accion'          => $accion,
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo'    => $estadoNuevo,
                'id_usuario'      => $usuario?->id,
                'usuario'         => $usuario?->correo ?? $usuario?->name ?? 'sistema',
                'detalle'         => $detalle,
                'created_at'      => now(),
            ]);
        } catch (Throwable $e) {
            // silencioso
        }
    }

    /**
     * Marcar una cita como Realizada, vincular el analisis y auditar la transicion.
     * Reemplaza el patron repetido Cita::where(...)->update(['estado' => 'Realizada', ...]).
     *
     * GUARD: la cita SOLO se marca Realizada si existe el analisis que la
     * justifica ($analisisId resuelto tras la creacion del registro).
     */
    public static function marcarRealizada($citaId, $analisisId): void
    {
        try {
            if (!$citaId) {
                // no hay cita, no hay nada que hacer
                return;
            }

            // GUARD: sin analisis que lo justifique NO se marca Realizada
            if (!$analisisId || !\App\Models\Analisis::where('id', $analisisId)->exists()) {
                \Log::warning('Cita NO marcada como realizada: no hay analisis que la justifique', [
                    'id_cita' => $citaId, 'id_analisis' => $analisisId,
                ]);
                return;
            }

            $cita = Cita::find($citaId);
            if (!$cita) {
                \Log::warning('Intento de marcar como realizada una cita que no existe', ['id_cita' => $citaId]);
                return;
            }

            $anterior = $cita->estado;

            if ($cita->estado !== 'Realizada') {
                $cita->estado = 'Realizada';
                $cita->id_analisis = $analisisId;
                $cita->save();

                self::registrar($cita, 'realizada', $anterior, 'Realizada', "Analisis vinculado: #{$analisisId}");
            }
        } catch (Throwable $e) {
            // registrar log
            \Log::error('Error al marcar cita como realizada', ['exception' => $e]);
        }
    }
}
