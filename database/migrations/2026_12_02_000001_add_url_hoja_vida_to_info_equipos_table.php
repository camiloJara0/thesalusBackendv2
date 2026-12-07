<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HOJA DE VIDA DE EQUIPOS — columna `url_hoja_vida` en `info_equipos`.
 *
 * Guarda la URL pública (S3) del documento de hoja de vida del equipo
 * médico (PDF/imagen). El binario vive en el bucket (`hojas-vida/{id}/`),
 * la BD solo referencia la URL (patrón del repositorio de PDFs en S3).
 * Migración ADITIVA (solo ADD COLUMN nullable) — idempotente.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('info_equipos', 'url_hoja_vida')) {
            Schema::table('info_equipos', function (Blueprint $table) {
                $table->string('url_hoja_vida', 500)->nullable()->after('registro_sanitario');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('info_equipos', 'url_hoja_vida')) {
            Schema::table('info_equipos', function (Blueprint $table) {
                $table->dropColumn('url_hoja_vida');
            });
        }
    }
};
