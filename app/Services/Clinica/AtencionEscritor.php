<?php

namespace App\Services\Clinica;

use App\Models\Atencion;
use App\Models\AtencionDetalle;
use App\Models\AtencionRevision;
use App\Models\MigracionLog;
use App\Models\ServicioClinico;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * FASE 3 — Doble escritura.
 *
 * Recorre en ambos modelos cada escritura clínica: el endpoint legacy sigue
 * siendo el camino de ejecución (ninguna regresión posible) y este escritor
 * replica el estado resultante al modelo híbrido (atenciones + atencion_detalles)
 * DENTRO de la misma transacción del endpoint.
 *
 * Política de falla: si la réplica falla, la escritura legacy JAMÁS se
 * interrumpe (seguridad clínica primero). Se registra en el log y la
 * conciliación nocturna (historia:migrar, idempotente) cierra cualquier hueco.
 *
 * API:
 *   crear($idAnalisis)       → primera replicación (store*)
 *   sincronizar($idAnalisis) → re-replica tras edición (update*) con diff en atencion_revisiones
 *   anular($idAnalisis)      → soft-delete (destroy*)
 *   replicar($idAnalisis)    → silencioso: try/catch + log (para hooks)
 */
class AtencionEscritor
{
    public const GRUPOS = ['actividades', 'medicamentos', 'procedimientos'];

    // ══════════════════════ API pública ══════════════════════

    /** Replicación silenciosa: nunca lanza, nunca interrumpe el flujo legacy. */
    public function replicar(int $idAnalisis, string $operacion = 'crear'): ?Atencion
    {
        try {
            return match ($operacion) {
                'crear' => $this->crear($idAnalisis),
                'sincronizar' => $this->sincronizar($idAnalisis),
                'anular' => $this->anular($idAnalisis),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::error('Doble escritura falló (la escritura legacy no se afectó)', [
                'operacion' => $operacion,
                'id_analisis' => $idAnalisis,
                'exception' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /** Primera replicación de un registro recién creado en legacy. */
    public function crear(int $idAnalisis): ?Atencion
    {
        return $this->replicarEstado($idAnalisis, revision: false);
    }

    /**
     * Re-replica el estado legacy actual tras una edición y registra el
     * diff estructurado en atencion_revisiones (auditoría de cambios).
     */
    public function sincronizar(int $idAnalisis, ?string $motivoEdicion = null): ?Atencion
    {
        return $this->replicarEstado($idAnalisis, revision: true, motivoEdicion: $motivoEdicion);
    }

    /** El registro legacy fue eliminado: anular la atención híbrida. */
    public function anular(int $idAnalisis): ?Atencion
    {
        $atencion = Atencion::withTrashed()->where('id_analisis', $idAnalisis)->first();

        if (!$atencion) {
            return null;
        }

        $atencion->estado = 'anulado';
        $atencion->save();
        $atencion->delete(); // soft-delete

        return $atencion;
    }

    // ══════════════════════ Núcleo ══════════════════════

    private function replicarEstado(int $idAnalisis, bool $revision = true, ?string $motivoEdicion = null): ?Atencion
    {
        // Lee el estado legacy ACTUAL (misma conexión: ve cambios no confirmados
        // de la transacción del endpoint que nos invocó).
        $a = DB::table('analises')->where('id', $idAnalisis)->first();

        if (!$a) {
            return null;
        }

        $servicio = ServicioClinico::where('id_servicio_legacy', $a->id_servicio)->first();

        if (!$servicio || !$servicio->id_plantilla_version_actual) {
            Log::warning('Doble escritura omitida: servicio legacy sin plantilla', [
                'id_analisis' => $idAnalisis, 'id_servicio_legacy' => $a->id_servicio,
            ]);
            return null;
        }

        $historia = DB::table('historia__clinicas')->where('id', $a->id_historia)->first();
        $nota = DB::table('notas')->where('id_analisis', $idAnalisis)->orderByDesc('id')->first();
        $terapia = DB::table('terapia')->where('id_analisis', $idAnalisis)->orderByDesc('id')->first();
        $examen = DB::table('examen_fisicos')->where('id_analisis', $idAnalisis)->orderByDesc('id')->first();
        $cita = DB::table('citas')->where('id_analisis', $idAnalisis)->orderByDesc('id')->first();

        $valores = $this->construirValores($a, $nota, $terapia, $examen);
        $atencion = Atencion::withTrashed()->where('id_analisis', $idAnalisis)->first();

        // ── snapshot "antes" para el diff de auditoría ──
        $antes = null;
        if ($revision && $atencion) {
            $antes = $this->snapshot($atencion);
        }

        $atributos = [
            'id_historia' => $a->id_historia,
            'id_paciente' => $historia->id_paciente ?? null,
            'id_profesional' => $a->id_medico,
            'id_servicio' => $servicio->id,
            'id_plantilla_version' => $servicio->id_plantilla_version_actual,
            'id_cita' => $cita->id ?? null,
            'fecha_atencion' => $nota->fecha_nota
                ?? $terapia->fecha
                ?? ($historia->fecha_historia ?? null)
                ?? substr((string) $a->created_at, 0, 10),
            'hora_atencion' => $nota->hora_nota ?? $terapia->hora ?? null,
            'motivo' => $a->motivo,
            'analisis' => $a->analisis,
            'observacion' => $a->observacion,
            'tratamiento' => $a->tratamiento,
            'sesion' => $terapia->sesion ?? null,
            'evolucion' => $terapia->evolucion ?? null,
            'resumen' => $this->construirResumen($a, $terapia),
            'valores' => $valores,
            'estado' => 'final',
            'updated_at' => $a->updated_at,
        ];

        if (!$atencion) {
            $atencion = new Atencion(array_merge($atributos, ['id_analisis' => $idAnalisis]));
            $atencion->created_at = $a->created_at;
            $atencion->save();

            MigracionLog::firstOrCreate(
                ['id_analisis' => $idAnalisis],
                ['id_atencion' => $atencion->id, 'checksum' => md5(json_encode($valores)), 'created_at' => now()]
            );
        } else {
            if ($atencion->trashed()) {
                $atencion->restore(); // reactivar si estaba anulada
            }
            $atencion->fill($atributos)->save();

            MigracionLog::where('id_analisis', $idAnalisis)
                ->update(['checksum' => md5(json_encode($valores))]);
        }

        // Diagnósticos CIE-10 / CIF: tablas de primera clase (RIPS); estampar referencia
        DB::table('diagnosticos')->where('id_analisis', $idAnalisis)
            ->update(['id_atencion' => $atencion->id]);
        DB::table('diagnostico_relacionados')->where('id_analisis', $idAnalisis)
            ->update(['id_atencion' => $atencion->id]);

        // ── detalles: reconstrucción total de los grupos gestionados ──
        AtencionDetalle::where('id_atencion', $atencion->id)
            ->whereIn('grupo', self::GRUPOS)->delete();
        $this->insertarDetalles($atencion, $idAnalisis, $nota);

        // ── revision de cambios ──
        if ($revision) {
            $this->registrarRevision($atencion, $antes, $this->snapshot($atencion), $motivoEdicion);
        }

        return $atencion;
    }

    private function construirValores(object $a, ?object $nota, ?object $terapia, ?object $examen): array
    {
        $valores = [];

        if ($nota) {
            $valores['direccion'] = $nota->direccion;
            $valores['tipo_analisis'] = $nota->tipoAnalisis;
            $valores['_origen'] = ['nota_id' => $nota->id];
        }

        if ($terapia) {
            $valores['objetivos'] = $terapia->objetivos;
            $valores['id_procedimiento'] = $terapia->id_procedimiento;
            $valores['_origen'] = array_merge($valores['_origen'] ?? [], ['terapia_id' => $terapia->id]);
        }

        if ($examen) {
            $sv = json_decode($examen->signosVitales, true);
            $valores['examen_fisico'] = [
                'peso' => $examen->peso !== null ? (float) $examen->peso : null,
                'altura' => $examen->altura !== null ? (float) $examen->altura : null,
                'otros' => $examen->otros,
                'signosVitales' => is_array($sv) ? $sv : null,
                '_origen_id' => $examen->id,
            ];
        }

        $valores['_pdf'] = [
            'pdf_almacenado' => $a->pdf_almacenado,
            'pdf_almacenado_at' => $a->pdf_almacenado_at,
        ];

        return $valores;
    }

    private function construirResumen(object $a, ?object $terapia): ?string
    {
        $base = $terapia->evolucion ?? $a->motivo ?? $a->analisis;

        return $base ? mb_substr(strip_tags($base), 0, 500) : null;
    }

    private function insertarDetalles(Atencion $atencion, int $idAnalisis, ?object $nota): void
    {
        $filas = [];
        $ts = now();

        // actividades de enfermería (descripcion_nota vía nota)
        if ($nota) {
            foreach (DB::table('descripcion_nota')->where('id_nota', $nota->id)->orderBy('id')->get() as $i => $act) {
                $filas[] = [
                    'id_atencion' => $atencion->id, 'grupo' => 'actividades', 'clave' => 'actividad',
                    'orden' => $i,
                    'texto' => mb_substr((string) $act->descripcion, 0, 255) ?: null,
                    'texto_largo' => $act->descripcion,
                    'hora' => $act->hora,
                    'extras' => json_encode(['tipo' => $act->tipo, 'id_origen' => $act->id], JSON_UNESCAPED_UNICODE),
                    'created_at' => $ts, 'updated_at' => $ts,
                ];
            }
        }

        // medicamentos
        foreach (DB::table('plan_manejo_medicamentos')->where('id_analisis', $idAnalisis)->orderBy('id')->get() as $i => $m) {
            $filas[] = [
                'id_atencion' => $atencion->id, 'grupo' => 'medicamentos', 'clave' => 'medicamento',
                'orden' => $i,
                'texto' => mb_substr((string) $m->medicamento, 0, 255) ?: null,
                'texto_largo' => $m->medicamento,
                'numero' => is_numeric($m->cantidad) ? $m->cantidad : null,
                'extras' => json_encode([
                    'codigo' => $m->codigo, 'dosis' => $m->dosis, 'cantidad' => $m->cantidad,
                    'observacion' => $m->observacion, 'id_paciente' => $m->id_paciente,
                    'id_medico' => $m->id_medico, 'id_origen' => $m->id,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $ts, 'updated_at' => $ts,
            ];
        }

        // procedimientos
        foreach (DB::table('plan_manejo_procedimientos')->where('id_analisis', $idAnalisis)->orderBy('id')->get() as $i => $p) {
            $filas[] = [
                'id_atencion' => $atencion->id, 'grupo' => 'procedimientos', 'clave' => 'procedimiento',
                'orden' => $i,
                'texto' => mb_substr((string) $p->procedimiento, 0, 255) ?: null,
                'numero' => $p->dias_asignados,
                'extras' => json_encode([
                    'codigo' => $p->codigo, 'observacion' => $p->observacion,
                    'dias_asignados' => $p->dias_asignados, 'id_medico' => $p->id_medico,
                    'id_paciente' => $p->id_paciente, 'id_origen' => $p->id,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $ts, 'updated_at' => $ts,
            ];
        }

        foreach (array_chunk($filas, 500) as $lote) {
            DB::table('atencion_detalles')->insert($lote);
        }
    }

    /** Snapshot comparado para el diff de revisiones. */
    private function snapshot(Atencion $atencion): array
    {
        return [
            'fecha_atencion' => (string) $atencion->fecha_atencion,
            'hora_atencion' => (string) $atencion->hora_atencion,
            'motivo' => $atencion->motivo,
            'analisis' => $atencion->analisis,
            'observacion' => $atencion->observacion,
            'tratamiento' => $atencion->tratamiento,
            'sesion' => $atencion->sesion,
            'evolucion' => $atencion->evolucion,
            'valores' => $atencion->valores,
            'detalles' => AtencionDetalle::where('id_atencion', $atencion->id)
                ->whereIn('grupo', self::GRUPOS)
                ->select('grupo', 'texto', 'texto_largo', 'hora', 'numero', 'extras')
                ->get()
                ->map(fn ($d) => json_encode($d, JSON_UNESCAPED_UNICODE))
                ->sort()->values()->all(),
        ];
    }

    private function registrarRevision(Atencion $atencion, ?array $antes, array $despues, ?string $motivo): void
    {
        if ($antes === null) {
            return;
        }

        $cambios = [];
        foreach ($despues as $campo => $nuevo) {
            $previo = $antes[$campo] ?? null;

            if (json_encode($previo, JSON_UNESCAPED_UNICODE) !== json_encode($nuevo, JSON_UNESCAPED_UNICODE)) {
                $cambios[$campo] = [
                    'antes' => $previo,
                    'despues' => $nuevo,
                ];
            }
        }

        if (empty($cambios)) {
            return;
        }

        AtencionRevision::create([
            'id_atencion' => $atencion->id,
            'user_id' => Auth::id(),
            'ip' => request()->ip(),
            'motivo' => $motivo ?? Str::limit(request()->route()?->getName() ?? 'edición', 250),
            'cambios' => $cambios,
            'created_at' => now(),
        ]);
    }
}
