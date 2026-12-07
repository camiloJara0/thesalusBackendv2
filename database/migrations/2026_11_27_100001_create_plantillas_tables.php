<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 0 — Definición dinámica de plantillas de servicios clínicos.
 * Catálogo versionado e inmutable: un registro clínico congela
 * id_plantilla_version para poder renderizarse siempre igual.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('plantillas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 50)->unique();      // 'nota_enfermeria', 'terapia_fisica'...
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->timestamps();
        });

        Schema::create('plantilla_versiones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_plantilla');
            $table->smallInteger('version')->unsigned()->default(1);
            $table->dateTime('vigencia_desde')->nullable();
            $table->dateTime('vigencia_hasta')->nullable();
            $table->text('cambios')->nullable();         // changelog legible
            $table->enum('estado', ['borrador', 'activa', 'retirada'])->default('borrador');
            $table->timestamps();

            $table->unique(['id_plantilla', 'version']);
            $table->foreign('id_plantilla')->references('id')->on('plantillas')->onDelete('cascade');
        });

        Schema::create('plantilla_secciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_plantilla_version');
            $table->string('clave', 50);                 // 'datos', 'examen_fisico'
            $table->string('nombre', 100);
            $table->smallInteger('orden')->unsigned()->default(0);
            $table->boolean('requerida')->default(true); // secciones opcionales según plantilla
            $table->json('visible_si')->nullable();      // visibilidad condicional de sección
            $table->timestamps();

            $table->unique(['id_plantilla_version', 'clave']);
            $table->foreign('id_plantilla_version')->references('id')->on('plantilla_versiones')->onDelete('cascade');
        });

        Schema::create('plantilla_campos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_plantilla_version');
            $table->unsignedBigInteger('id_seccion');
            $table->string('clave', 60);                 // ruta en `valores`
            $table->string('label', 150);
            $table->string('tipo', 30);                  // text|textarea|number|date|time|select|multiselect|
                                                         // checkbox|radio|imagen|archivo|firma|profesional|
                                                         // diagnostico|medicamento|procedimiento|escala|checklist
            $table->enum('nivel_extraccion', ['columna', 'json', 'detalle'])->default('json');
            $table->string('grupo_clave', 60)->nullable(); // campos detalle: 'actividades'...
            $table->json('opciones')->nullable();          // {items:[{valor,label}], tabla:'cie10'}
            $table->json('validaciones')->nullable();      // {min,max,regex,paso,longitud}
            $table->json('valor_defecto')->nullable();
            $table->boolean('obligatorio')->default(false);
            $table->json('obligatorio_si')->nullable();    // regla condicional
            $table->json('visible_si')->nullable();        // dependencia entre campos
            $table->text('ayuda')->nullable();
            $table->smallInteger('orden')->unsigned()->default(0);
            $table->timestamps();

            $table->unique(['id_plantilla_version', 'clave']);
            $table->foreign('id_plantilla_version')->references('id')->on('plantilla_versiones')->onDelete('cascade');
            $table->foreign('id_seccion')->references('id')->on('plantilla_secciones')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::dropIfExists('plantilla_campos');
        Schema::dropIfExists('plantilla_secciones');
        Schema::dropIfExists('plantilla_versiones');
        Schema::dropIfExists('plantillas');
    }
};
