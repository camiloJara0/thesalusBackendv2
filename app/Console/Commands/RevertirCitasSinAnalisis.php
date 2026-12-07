<?php

namespace App\Console\Commands;

use App\Models\Cita;
use App\Support\CitaAuditoria;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RECONCILIACIÓN — citas 'Realizada' sin el análisis que las justifica.
 *
 * Causa histórica: la FK citas.id_analisis es ON DELETE SET NULL; al eliminar
 * un análisis la cita quedaba 'Realizada' sin registro asociado. Este comando
 * revierte esas citas a 'Inactiva' (pendiente) y audita la reversión.
 *
 * Por defecto SOLO toca las citas que pasaron por el flujo real (tienen
 * auditoría 'realizada'); con --forzar incluye las sembradas de demo.
 *
 * php artisan citas:revertir-sin-analisis [--forzar]
 */
class RevertirCitasSinAnalisis extends Command
{
    protected $signature = 'citas:revertir-sin-analisis {--forzar : Incluir citas sin auditoría (datos sembrados)}';

    protected $description = 'Revirtiendo citas Realizada sin análisis a Inactiva (con auditoría de la reversión)';

    public function handle(): int
    {
        $query = Cita::query()
            ->where('estado', 'Realizada')
            ->whereNull('id_analisis');

        $soloAuditadas = !$this->option('forzar');

        if ($soloAuditadas) {
            $query->whereHas('auditorias', fn ($q) => $q->where('accion', 'realizada'));
        }

        $citas = $query->get();

        if ($citas->isEmpty()) {
            $this->info('No hay citas Realizada sin análisis para revertir.');
            return self::SUCCESS;
        }

        $this->info("Citas a revertir: {$citas->count()}");

        $revertidas = 0;

        foreach ($citas as $cita) {
            DB::beginTransaction();
            try {
                $cita->estado = 'Inactiva';
                $cita->save();

                CitaAuditoria::registrar(
                    $cita, 'cancelada', 'Realizada', 'Inactiva',
                    'Reconciliación: la cita quedaba Realizada sin análisis que la justifique'
                );

                DB::commit();
                $revertidas++;
            } catch (\Throwable $e) {
                DB::rollBack();
                $this->error("Fallo en cita #{$cita->id}: {$e->getMessage()}");
            }
        }

        $this->info("Revertidas: {$revertidas}");

        return self::SUCCESS;
    }
}
