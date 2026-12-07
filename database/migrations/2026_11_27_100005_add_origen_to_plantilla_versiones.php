<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Distingue versiones DISEÑADAS (id_version_origen NULL, fuente del clonado)
 * de versiones propias de un SERVICIO (clones con secciones recortadas).
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('plantilla_versiones', 'id_version_origen')) {
            Schema::table('plantilla_versiones', function ($t) {
                $t->unsignedBigInteger('id_version_origen')->nullable()->after('id_plantilla')->index();
                $t->foreign('id_version_origen')->references('id')->on('plantilla_versiones')->onDelete('set null');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('plantilla_versiones', 'id_version_origen')) {
            Schema::table('plantilla_versiones', function ($t) {
                $t->dropForeign(['id_version_origen']);
                $t->dropIndex(['id_version_origen']);
                $t->dropColumn('id_version_origen');
            });
        }
    }
};
