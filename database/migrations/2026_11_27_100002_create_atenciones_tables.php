<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 1 — Espina relacional del modelo híbrido.
 *
 * atenciones: UNA fila por atención clínica (sucesor conceptual de `analises`)
 *   - columnas canónicas (nivel_extraccion='columna'): fecha/hora/motivo/analisis/...
 *   - valores JSON (nivel_extraccion='json'): grupos pequeños (signos vitales, escalas)
 *   - resumen denormalizado para listados y búsqueda
 * atencion_detalles: filas TIPADAS para grupos N-M (actividades, medicamentos,
 *   procedimientos) — sucesor de descripcion_nota y plan_manejo_*.
 * atencion_adjuntos: metadatos de imágenes/archivos en S3 (la ruta es la clave
 *   del objeto; el binario vive en el bucket, no en la BD).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('atenciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_analisis')->nullable()->unique(); // origen legacy (coexistencia)
            $table->unsignedBigInteger('id_historia');
            $table->unsignedBigInteger('id_paciente');       // denormalizado para alcance y índices
            $table->unsignedBigInteger('id_profesional');
            $table->unsignedBigInteger('id_servicio');       // catálogo `servicios`
            $table->unsignedBigInteger('id_plantilla_version');
            $table->unsignedBigInteger('id_cita')->nullable();

            $table->date('fecha_atencion')->nullable();
            $table->time('hora_atencion')->nullable();

            // ── Columnas canónicas ──
            $table->text('motivo')->nullable();
            $table->text('analisis')->nullable();
            $table->text('observacion')->nullable();
            $table->text('tratamiento')->nullable();
            $table->text('sesion')->nullable();
            $table->text('evolucion')->nullable();

            $table->string('resumen', 500)->nullable();      // listados + FULLTEXT
            $table->json('valores')->nullable();             // nivel_extraccion='json'
            $table->enum('estado', ['borrador', 'final', 'anulado'])->default('final');
            $table->string('firma_atencion', 120)->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['id_paciente', 'fecha_atencion'], 'idx_atenc_pac_fecha');
            $table->index(['id_servicio', 'fecha_atencion'], 'idx_atenc_serv_fecha');
            $table->index(['id_profesional', 'fecha_atencion'], 'idx_atenc_prof_fecha');
            $table->index('id_historia', 'idx_atenc_historia');
            $table->index('id_cita', 'idx_atenc_cita');

            $table->foreign('id_historia')->references('id')->on('historia__clinicas')->onDelete('cascade');
            $table->foreign('id_paciente')->references('id')->on('pacientes')->onDelete('cascade');
            $table->foreign('id_profesional')->references('id')->on('profesionals')->onDelete('restrict');
            $table->foreign('id_plantilla_version')->references('id')->on('plantilla_versiones')->onDelete('restrict');
            $table->foreign('id_cita')->references('id')->on('citas')->onDelete('set null');
        });

        Schema::create('atencion_detalles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_atencion');
            $table->string('grupo', 60);                 // 'actividades','medicamentos','procedimientos'
            $table->string('clave', 60);                 // campo de la plantilla
            $table->smallInteger('orden')->unsigned()->default(0);

            // Columnas tipadas (el motor escribe según nivel_extraccion='detalle')
            $table->string('texto', 255)->nullable();
            $table->text('texto_largo')->nullable();
            $table->decimal('numero', 12, 4)->nullable();
            $table->date('fecha')->nullable();
            $table->time('hora')->nullable();
            $table->boolean('booleano')->nullable();
            $table->string('codigo_cie10', 20)->nullable();
            $table->unsignedBigInteger('referencia_id')->nullable();
            $table->json('extras')->nullable();          // {id_origen, ...}

            $table->timestamps();

            $table->index(['id_atencion', 'grupo', 'orden'], 'idx_det_atencion_grupo');
            $table->index(['grupo', 'codigo_cie10'], 'idx_det_grupo_cie');   // indicadores CIE-10
            $table->index(['grupo', 'referencia_id'], 'idx_det_referencia');
            $table->foreign('id_atencion')->references('id')->on('atenciones')->onDelete('cascade');
        });

        Schema::create('atencion_adjuntos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_atencion');
            $table->unsignedBigInteger('id_campo')->nullable();
            $table->enum('tipo', ['imagen', 'archivo']);
            $table->string('ruta', 500);                 // clave del objeto en S3
            $table->string('nombre_original', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('tamano_bytes')->nullable();
            $table->smallInteger('orden')->unsigned()->default(0);
            $table->string('descripcion', 255)->nullable();
            $table->timestamps();

            $table->index(['id_atencion', 'id_campo'], 'idx_adj_atencion_campo');
            $table->foreign('id_atencion')->references('id')->on('atenciones')->onDelete('cascade');
        });

        Schema::create('atencion_revisiones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_atencion');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('motivo', 255)->nullable();
            $table->json('cambios')->nullable();         // {campo: {antes, despues}}
            $table->dateTime('created_at')->nullable();

            $table->index(['id_atencion', 'created_at'], 'idx_rev_atencion_fecha');
            $table->foreign('id_atencion')->references('id')->on('atenciones')->onDelete('cascade');
        });

        // Idempotencia del ETL: id_analisis → id_atencion (+checksum de conciliación)
        Schema::create('migracion_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_analisis')->unique();
            $table->unsignedBigInteger('id_atencion');
            $table->string('checksum', 64)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('migracion_log');
        Schema::dropIfExists('atencion_revisiones');
        Schema::dropIfExists('atencion_adjuntos');
        Schema::dropIfExists('atencion_detalles');
        Schema::dropIfExists('atenciones');
    }
};
