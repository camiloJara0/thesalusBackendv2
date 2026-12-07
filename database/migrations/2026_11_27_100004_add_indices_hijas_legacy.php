<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Índices faltantes en tablas hijas legacy usados por el ETL y las lecturas
 * del adaptador (descripcion_nota nunca tuvo FK/index en id_nota).
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasTable('descripcion_nota') && !self::tieneIndice('descripcion_nota', 'id_nota')) {
            Schema::table('descripcion_nota', function ($t) {
                $t->index('id_nota', 'idx_descripcion_nota_id_nota');
            });
        }

        if (Schema::hasTable('terapia') && !self::tieneIndice('terapia', 'id_analisis')) {
            Schema::table('terapia', function ($t) {
                $t->index('id_analisis', 'idx_terapia_id_analisis');
            });
        }

        if (Schema::hasTable('examen_fisicos') && !self::tieneIndice('examen_fisicos', 'id_analisis')) {
            Schema::table('examen_fisicos', function ($t) {
                $t->index('id_analisis', 'idx_examen_fisicos_id_analisis');
            });
        }
    }

    public function down()
    {
        foreach ([
            ['descripcion_nota', 'idx_descripcion_nota_id_nota'],
            ['terapia', 'idx_terapia_id_analisis'],
            ['examen_fisicos', 'idx_examen_fisicos_id_analisis'],
        ] as [$tabla, $indice]) {
            if (self::tieneIndice($tabla, $indice)) {
                Schema::table($tabla, function ($t) use ($indice) {
                    $t->dropIndex($indice);
                });
            }
        }
    }

    private static function tieneIndice(string $tabla, string $indice): bool
    {
        return collect(DB::select("SHOW INDEX FROM {$tabla}"))->contains('Key_name', $indice);
    }
};
