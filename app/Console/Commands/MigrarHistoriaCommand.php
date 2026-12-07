<?php

namespace App\Console\Commands;

use App\Models\Atencion;
use App\Models\AtencionDetalle;
use App\Models\MigracionLog;
use App\Models\ServicioClinico;
use App\Models\Historia_Clinica;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * FASE 1 — Backfill idempotente de `analises` (+tablas hijas) hacia el
 * modelo híbrido (`atenciones` + `atencion_detalles` + `valores`).
 *
 *   php artisan historia:migrar              # migra lo pendiente
 *   php artisan historia:migrar --conciliar  # compara conteos legacy vs nuevo
 *
 * Idempotencia: `migracion_log` (id_analisis único) evita duplicados; puede
 * re-ejecutarse sin riesgo. Las tablas legacy NUNCA se modifican (solo se
 * estampa `id_atencion` en diagnosticos/diagnostico_relacionados, columna
 * nueva y nula, requerida por la decisión de mantenerlas de primera clase
 * para RIPS).
 *
 * Rendimiento: precarga TODAS las tablas hijas en memoria (volumen acotado:
 * notas 3.6k, terapia 4.5k, descripcion_nota 48.8k, planes <1k) y hace
 * inserts por lote con una transacción por chunk — no una consulta/commit
 * por fila.
 */
class MigrarHistoriaCommand extends Command
{
    protected $signature = 'historia:migrar
                            {--chunk=500 : Tamaño de lote}
                            {--conciliar : Solo compara conteos legacy vs nuevo modelo}';

    protected $description = 'Migra historias clínicas legacy al modelo híbrido (atenciones)';

    public function handle(): int
    {
        if ($this->option('conciliar')) {
            return $this->conciliar();
        }

        $serviciosPorLegacy = ServicioClinico::whereNotNull('id_servicio_legacy')
            ->pluck('id', 'id_servicio_legacy');

        if ($serviciosPorLegacy->isEmpty()) {
            $this->error('El catálogo servicios está vacío. Ejecuta primero: php artisan db:seed --class=ClinicaCatalogoSeeder');
            return self::FAILURE;
        }

        $total = DB::table('analises')->count();
        $pendientes = DB::table('analises')
            ->whereNotIn('id', MigracionLog::select('id_analisis'))
            ->count();

        $this->info("Atenciones legacy: {$total} · Pendientes de migrar: {$pendientes}");

        if ($pendientes === 0) {
            $this->info('Nada por migrar.');
            return self::SUCCESS;
        }

        $this->info('Precargando tablas hijas en memoria...');
        $hijas = $this->precargarHijas();
        $this->info('Listo. Migrando...');

        $bar = $this->output->createProgressBar($pendientes);
        $bar->start();
        $migrados = 0;
        $chunk = max(1, (int) $this->option('chunk'));

        DB::table('analises')
            ->whereNotIn('id', MigracionLog::select('id_analisis'))
            ->orderBy('id')
            ->chunkById($chunk, function ($analises) use (&$migrados, $bar, $serviciosPorLegacy, $hijas, $chunk) {
                // Una transacción por chunk (no por fila): ~100x menos commits
                DB::beginTransaction();
                try {
                    foreach ($analises as $a) {
                        $this->migrarUno($a, $serviciosPorLegacy, $hijas);
                        $migrados++;
                        $bar->advance();
                    }
                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                    $this->error("  [error] lote desde analisis {$analises[0]->id}: {$e->getMessage()}");
                }
            }, 'id');

        $bar->finish();
        $this->newLine(2);
        $this->info("Migración completada: {$migrados} atención(es) procesadas.");

        return $this->conciliar();
    }

    /** Precarga en memoria: notas, terapia, examen_fisicos, descripcion_nota, planes. */
    private function precargarHijas(): array
    {
        $agrupar = function ($tabla) {
            $mapa = [];
            DB::table($tabla)->orderBy('id')->get()->each(function ($row) use (&$mapa) {
                $mapa[$row->id_analisis][] = $row;
            });
            return $mapa;
        };

        // descripcion_nota es hija de notas (id_nota), no de analises:
        // se agrupa por id_analisis a través de la nota dueña.
        $notas = $agrupar('notas');
        $mapaNota = [];
        foreach ($notas as $idAnalisis => $filas) {
            foreach ($filas as $n) {
                $mapaNota[$n->id] = $idAnalisis;
            }
        }
        $actividades = [];
        DB::table('descripcion_nota')->orderBy('id')->get()->each(function ($row) use (&$actividades, $mapaNota) {
            $idAnalisis = $mapaNota[$row->id_nota] ?? null;
            if ($idAnalisis !== null) {
                $actividades[$idAnalisis][] = $row;
            }
        });

        return [
            'notas' => $notas,
            'terapia' => $agrupar('terapia'),
            'examen_fisicos' => $agrupar('examen_fisicos'),
            'actividades' => $actividades,
            'medicamentos' => $agrupar('plan_manejo_medicamentos'),
            'procedimientos' => $agrupar('plan_manejo_procedimientos'),
            'historias' => Historia_Clinica::pluck('id_paciente', 'id'),
        ];
    }

    private function migrarUno(object $a, $serviciosPorLegacy, array $hijas): void
    {
        // Idempotencia (carrera entre procesos / re-ejecución)
        if (MigracionLog::where('id_analisis', $a->id)->exists()) {
            return;
        }

        $idServicio = $serviciosPorLegacy[$a->id_servicio] ?? null;
        if (!$idServicio) {
            return; // servicio sin catálogo: se reporta en la conciliación
        }

        $servicio = ServicioClinico::find($idServicio);

        $nota = ($hijas['notas'][$a->id][0] ?? null);
        $terapia = ($hijas['terapia'][$a->id][0] ?? null);
        $examen = ($hijas['examen_fisicos'][$a->id][0] ?? null);

        $fecha = $nota->fecha_nota
            ?? $terapia->fecha
            ?? ($hijas['historias'][$a->id_historia] ? substr((string) $a->created_at, 0, 10) : null)
            ?? substr((string) $a->created_at, 0, 10);
        $hora = $nota->hora_nota ?? $terapia->hora ?? null;

        $valores = $this->construirValores($a, $nota, $terapia, $examen);

        $atencion = new Atencion([
            'id_analisis' => $a->id,
            'id_historia' => $a->id_historia,
            'id_paciente' => $hijas['historias'][$a->id_historia] ?? null,
            'id_profesional' => $a->id_medico,
            'id_servicio' => $idServicio,
            'id_plantilla_version' => $servicio->id_plantilla_version_actual,
            'fecha_atencion' => $fecha,
            'hora_atencion' => $hora,
            'motivo' => $a->motivo,
            'analisis' => $a->analisis,
            'observacion' => $a->observacion,
            'tratamiento' => $a->tratamiento,
            'sesion' => $terapia->sesion ?? null,
            'evolucion' => $terapia->evolucion ?? null,
            'resumen' => $this->construirResumen($a, $nota, $terapia),
            'valores' => $valores,
            'estado' => 'final',
        ]);
        $atencion->created_at = $a->created_at;
        $atencion->updated_at = $a->updated_at;
        $atencion->save();

        $this->insertarDetalles($atencion, $a, $hijas);

        // Diagnósticos (CIE-10) y CIF: tablas de primera clase para RIPS.
        // Solo se estampa la referencia a la atención nueva (columna nula aditiva).
        DB::table('diagnosticos')->where('id_analisis', $a->id)
            ->update(['id_atencion' => $atencion->id]);
        DB::table('diagnostico_relacionados')->where('id_analisis', $a->id)
            ->update(['id_atencion' => $atencion->id]);

        MigracionLog::create([
            'id_analisis' => $a->id,
            'id_atencion' => $atencion->id,
            'checksum' => md5(json_encode($valores)),
            'created_at' => now(),
        ]);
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

    private function construirResumen(object $a, ?object $nota, ?object $terapia): ?string
    {
        $base = $terapia->evolucion
            ?? $a->motivo
            ?? $a->analisis;

        return $base ? mb_substr(strip_tags($base), 0, 500) : null;
    }

    private function insertarDetalles(Atencion $atencion, object $a, array $hijas): void
    {
        $filas = [];
        $ts = now();

        // actividades de enfermería (descripcion_nota)
        $orden = 0;
        foreach ($hijas['actividades'][$a->id] ?? [] as $act) {
            $filas[] = [
                'id_atencion' => $atencion->id, 'grupo' => 'actividades', 'clave' => 'actividad',
                'orden' => $orden++,
                'texto' => mb_substr((string) $act->descripcion, 0, 255) ?: null,
                'texto_largo' => $act->descripcion,
                'hora' => $act->hora,
                'extras' => json_encode(['tipo' => $act->tipo, 'id_origen' => $act->id], JSON_UNESCAPED_UNICODE),
                'created_at' => $ts, 'updated_at' => $ts,
            ];
        }

        // plan de manejo medicamentos
        $orden = 0;
        foreach ($hijas['medicamentos'][$a->id] ?? [] as $m) {
            $filas[] = [
                'id_atencion' => $atencion->id, 'grupo' => 'medicamentos', 'clave' => 'medicamento',
                'orden' => $orden++,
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

        // plan de manejo procedimientos
        $orden = 0;
        foreach ($hijas['procedimientos'][$a->id] ?? [] as $p) {
            $filas[] = [
                'id_atencion' => $atencion->id, 'grupo' => 'procedimientos', 'clave' => 'procedimiento',
                'orden' => $orden++,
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

        if ($filas) {
            foreach (array_chunk($filas, 500) as $lote) {
                DB::table('atencion_detalles')->insert($lote);
            }
        }
    }

    /** Comparación de conteos legacy vs nuevo modelo. */
    private function conciliar(): int
    {
        $legacy = DB::table('analises')->count();
        $nuevo = Atencion::whereNotNull('id_analisis')->count();
        $pendientes = DB::table('analises')
            ->whereNotIn('id', MigracionLog::select('id_analisis'))
            ->count();

        $detallesLegacy = DB::table('descripcion_nota')->count()
            + DB::table('plan_manejo_medicamentos')->whereNotNull('id_analisis')->count()
            + DB::table('plan_manejo_procedimientos')->whereNotNull('id_analisis')->count();
        $detallesNuevo = AtencionDetalle::count();

        $this->table(
            ['métrica', 'legacy', 'nuevo'],
            [
                ['atenciones', $legacy, $nuevo],
                ['pendientes', $pendientes, '—'],
                ['detalles (actividades+planes)', $detallesLegacy, $detallesNuevo],
            ]
        );

        if ($pendientes === 0 && $nuevo === $legacy) {
            $this->info('Paridad de espina: OK');
            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
