<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Registro rápido de paciente: columnas clínicas/de contacto de
 * informacion_users deben aceptar NULL (la migración original tenía la
 * grafía incorrecta "nulleable()", que Laravel ignora y deja NOT NULL).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('informacion_users', function () {
            DB::statement('ALTER TABLE informacion_users
                MODIFY type_doc VARCHAR(20) NULL,
                MODIFY celular VARCHAR(20) NULL,
                MODIFY nacimiento DATE NULL,
                MODIFY direccion TEXT NULL,
                MODIFY municipio VARCHAR(100) NULL,
                MODIFY departamento VARCHAR(100) NULL,
                MODIFY barrio VARCHAR(100) NULL,
                MODIFY zona VARCHAR(50) NULL');
        });
    }

    public function down()
    {
        // Los datos existentes quedan intactos; solo se restablece NOT NULL
        DB::statement("UPDATE informacion_users SET type_doc = 'CC' WHERE type_doc IS NULL");
        DB::statement("UPDATE informacion_users SET celular = '' WHERE celular IS NULL");
        DB::statement("UPDATE informacion_users SET nacimiento = '2000-01-01' WHERE nacimiento IS NULL");
        DB::statement('ALTER TABLE informacion_users
            MODIFY type_doc VARCHAR(20) NOT NULL,
            MODIFY celular VARCHAR(20) NOT NULL,
            MODIFY nacimiento DATE NOT NULL,
            MODIFY direccion TEXT NOT NULL,
            MODIFY municipio VARCHAR(100) NOT NULL,
            MODIFY departamento VARCHAR(100) NOT NULL,
            MODIFY barrio VARCHAR(100) NOT NULL,
            MODIFY zona VARCHAR(50) NOT NULL');
    }
};
