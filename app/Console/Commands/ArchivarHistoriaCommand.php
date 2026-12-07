<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * FASE 5 — Archivado de tablas legacy (NUNCA DROP: trazabilidad clínica).
 *
 * Renombra las tablas sustituidas por el modelo híbrido a _legacy_YYYYMMDD_*
 * y guarda el mapeo en storage/app/legado_tablas.json.
 *
 * GUARDAS (el comando se niega a ejecutarse si fallan):
 *  1. Sin registros legacy pendientes de migrar (historia:migrar --conciliar OK).
 *  2. Paridad de conteos legacy = nuevo.
 *  3. --forzar explícito (es una operación de una sola vía en producción).
 *
 * PRERREQUISITO OPERATIVO (documentado en el plan): todas las rutas de
 * ESCRITURA deben haber migrado al motor de plantillas antes de archivar,
 * porque los store* legacy (storeNota, TerapiaController@store…) aún escriben
 * en estas tablas como espejo de la Fase 3. Mientras la doble escritura esté
 * activa, NO archivar.
 *
 * php artisan historia:archivar --forzar
 */
class ArchivarHistoriaCommand extends Command
{
    protected $signature = 'historia:archivar {--forzar : Confirma el renombrado irreversible}';

    protected $description = 'Fase 5: archiva las tablas legacy del modelo híbrido (rename, nunca drop)';

    /** Tablas que el modelo híbrido SUSTITUYE. */
    protected array $tablas = [
        'analises',
        'notas',
        'descripcion_nota',
        'terapia',
        'examen_fisicos',
        'plan_manejo_medicamentos',
        'plan_manejo_procedimientos',
    ];

    public function handle(): int
    {
        if (!$this->option('forzar')) {
            $this->error('Operación de una sola vía. Confirma con --forzar (tras validar paridad y detener las escrituras legacy).');
            return self::FAILURE;
        }

        // ── Guarda 1: sin pendientes ──
        $pendientes = DB::table('analises')
            ->whereNotIn('id', DB::table('migracion_log')->select('id_analisis'))
            ->count();

        if ($pendientes > 0) {
            $this->error("Hay {$pendientes} registro(s) legacy sin migrar. Ejecuta php artisan historia:migrar primero.");
            return self::FAILURE;
        }

        // ── Guarda 2: paridad de espina ──
        $legacy = DB::table('analises')->count();
        $nuevo = DB::table('atenciones')->whereNotNull('id_analisis')->count();

        if ($legacy !== $nuevo) {
            $this->error("Paridad rota: analises={$legacy} atenciones migradas={$nuevo}. No archivar.");
            return self::FAILURE;
        }

        // ── Guarda 3: archivos de trabajo ya existentes ──
        foreach ($this->tablas as $tabla) {
            $destino = '_legacy_' . date('Ymd') . '_' . $tabla;
            if (Schema::hasTable($destino)) {
                $this->error("La tabla destino '{$destino}' ya existe.");
                return self::FAILURE;
            }
        }

        $this->warn('Archivado de tablas legacy (rename, irreversible en producción):');
        foreach ($this->tablas as $tabla) {
            $this->line("  {$tabla} → _legacy_" . date('Ymd') . "_{$tabla}");
        }

        if (!$this->confirm('¿Continuar? Los FK de tablas hijas hacia estas tablas se conservan vía nombres de tabla en el esquema (MySQL actualiza los FK al renombrar).')) {
            return self::FAILURE;
        }

        $mapeo = [];
        foreach ($this->tablas as $tabla) {
            if (!Schema::hasTable($tabla)) {
                $this->warn("  [skip] {$tabla} no existe");
                continue;
            }

            $destino = '_legacy_' . date('Ymd') . '_' . $tabla;
            DB::statement("RENAME TABLE `{$tabla}` TO `{$destino}`");
            $filas = DB::table($destino)->count();
            $mapeo[$tabla] = ['destino' => $destino, 'filas' => $filas, 'archivado_en' => now()->toDateTimeString()];
            $this->info("  ✓ {$tabla} → {$destino} ({$filas} filas)");
        }

        Storage::disk('local')->put('legado_tablas.json', json_encode($mapeo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->newLine();
        $this->info('Mapeo guardado en storage/app/legado_tablas.json');
        $this->info('Recordatorio: diagnosticos / diagnostico_relacionados (RIPS), plan_manejo_insumos / plan_manejo_equipos y historia__clinicas permanecen activos.');

        AuditLogMaybe($mapeo);

        return self::SUCCESS;
    }
}

/** Auditoría del archivado (helper local, silencioso). */
function AuditLogMaybe(array $mapeo): void
{
    try {
        \App\Support\Audit::log('historia.archivado', [
            'descripcion' => 'Tablas legacy renombradas (Fase 5)',
            'datos' => $mapeo,
        ]);
    } catch (\Throwable $e) {
        // silencioso
    }
}
