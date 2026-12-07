<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 0 — Catálogo `servicios` (evolución de la tabla legacy `servicio`)
 * con enlace a la plantilla vigente.
 *
 * DECISIÓN DE DISEÑO: `diagnosticos` (CIE-10) y `diagnostico_relacionados` (CIF)
 * permanecen como tablas de primera clase — son fuente de RIPS/Facturación y
 * se consultan directamente. Solo se agrega `id_atencion` (nulo) para que las
 * escrituras del nuevo modelo puedan referenciarlas sin migrar datos.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('servicios', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 50)->unique();      // 'ENF', 'FT', 'MED'...
            $table->string('nombre', 150);               // legacy: servicio.name
            $table->unsignedBigInteger('id_plantilla_version_actual')->nullable();
            $table->unsignedBigInteger('id_servicio_legacy')->nullable()->unique(); // servicio.id
            $table->boolean('estado')->default(true);
            $table->timestamps();

            $table->foreign('id_plantilla_version_actual')
                  ->references('id')->on('plantilla_versiones')->onDelete('set null');
        });

        Schema::table('diagnosticos', function (Blueprint $table) {
            $table->unsignedBigInteger('id_atencion')->nullable()->after('id_analisis')->index();
        });

        Schema::table('diagnostico_relacionados', function (Blueprint $table) {
            $table->unsignedBigInteger('id_atencion')->nullable()->after('id_analisis')->index();
        });
    }

    public function down()
    {
        Schema::table('diagnostico_relacionados', function (Blueprint $table) {
            $table->dropIndex(['id_atencion']);
            $table->dropColumn('id_atencion');
        });

        Schema::table('diagnosticos', function (Blueprint $table) {
            $table->dropIndex(['id_atencion']);
            $table->dropColumn('id_atencion');
        });

        Schema::dropIfExists('servicios');
    }
};
