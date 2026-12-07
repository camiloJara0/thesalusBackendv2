<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * @return void
     */
    public function run()
    {
        $this->call(EmpresaUsuarioSeeder::class);
        $this->call(SuperadminSeeder::class); // requiere SUPERADMIN_PASSWORD en .env
        $this->call(PermisosSeeder::class);
        $this->call(EPSSeeder::class);

        // Kardex dinámico (ejecutar después de migrate)
        $this->call(KardexPlantillasSeeder::class);
        $this->call(MigrarKardexDatosSeeder::class);

        // Modelo híbrido de historias clínicas: catálogo de servicios + plantillas
        // (el backfill de datos históricos se ejecuta aparte con: php artisan historia:migrar)
        $this->call(ClinicaCatalogoSeeder::class);
        $this->call(PlantillasCuidadoSeeder::class);
    }
}
