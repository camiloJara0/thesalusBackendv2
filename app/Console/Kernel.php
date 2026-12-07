<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('queue:work database --stop-when-empty --tries=2 --timeout=180')
            ->everyMinute()
            ->withoutOverlapping();

        $schedule->command('exports:prune')->daily();

        // Libera cupos si un worker murio sin finalizar exportaciones
        $schedule->command('exports:reap')->everyFifteenMinutes();

        // Consolida metricas diarias de la API desde cache
        $schedule->command('metricas:flush')->dailyAt('00:05');

        // FASE 3: conciliación nocturna del modelo híbrido. La doble escritura
        // hace la réplica en línea; esta ejecución idempotente cierra cualquier
        // hueco (fallas de réplica o escrituras legacy sin hook) y reporta paridad.
        $schedule->command('historia:migrar --chunk=1000')->dailyAt('00:15');
        $schedule->command('historia:migrar --conciliar')->dailyAt('00:20');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
