<?php

namespace Tests\Feature;

use Tests\TestCase;
use Tests\Traits\WithApiUser;
use App\Models\User;
use App\Models\InformacionUser;
use App\Models\Eps;
use App\Models\Paciente;
use App\Models\Cita;
use App\Models\Profesion;
use App\Models\Profesional;
use App\Models\Servicio;
use App\Models\Analisis;
use App\Models\Atencion;
use Database\Seeders\PlantillasCuidadoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MOTOR DE ATENCIONES (atenciones/guardar): registro final marca la cita
 * Realizada y genera el análisis; el BORRADOR no marca cita ni genera
 * análisis, y solo su creador (created_by) puede editarlo/finalizarlo.
 *
 * Ejecutar contra thesalus_pruebas: DB_DATABASE=thesalus_pruebas
 */
class AtencionMotorTest extends TestCase
{
    use RefreshDatabase, WithApiUser;

    private string $tokenProfesional;
    private int $idProfesional;
    private Paciente $paciente;
    private Servicio $servicio;
    private Cita $cita;

    protected function setUp(): void
    {
        parent::setUp();

        // El PDF en cola queda fuera del alcance de estas pruebas
        config(['exports.pdf.generar_al_guardar' => false]);
        config(['exports.pdf.reutilizar' => false]);

        // El controller hace DB::commit() a nivel 1 (commit REAL en MySQL):
        // el rollback de RefreshDatabase no alcanza, así que limpiamos
        // explícitamente los datos antes de sembrar.
        $this->limpiarDatos();

        $this->seed(PlantillasCuidadoSeeder::class);

        $data = $this->createProfesionalUser();
        $this->tokenProfesional = $this->loginAs($data['user']);
        $this->idProfesional = $data['profesional']->id;

        $eps = Eps::factory()->create();
        $infoP = InformacionUser::factory()->create();
        $this->paciente = Paciente::factory()->create([
            'id_eps' => $eps->id,
            'id_infoUsuario' => $infoP->id,
        ]);

        $this->servicio = Servicio::where('plantilla', 'Cuidado del Paciente')->firstOrFail();

        $this->cita = Cita::create([
            'id_paciente' => $this->paciente->id,
            'id_medico' => $this->idProfesional,
            'id_servicio' => $this->servicio->id,
            'motivo' => 'Cuidado domiciliario',
            'fecha' => now()->toDateString(),
            'hora' => '08:00:00',
            'estado' => 'Inactiva',
        ]);
    }

    private function headers(): array
    {
        return $this->authHeaders($this->tokenProfesional);
    }

    /** Limpieza transaccional (DELETE, no TRUNCATE: no hace commit implícito). */
    private function limpiarDatos(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        foreach ([
            'cita_auditorias', 'citas', 'atencion_detalles', 'atencion_adjuntos',
            'atencion_revisiones', 'migracion_log', 'atenciones', 'analises',
            'diagnostico_relacionados', 'diagnosticos', 'notas', 'descripcion_nota',
            'terapia', 'examen_fisicos', 'plan_manejo_medicamentos',
            'plan_manejo_procedimientos', 'historia__clinicas', 'pacientes', 'eps',
            'informacion_users', 'users', 'profesionals', 'profesions', 'empresas',
            'servicios', 'servicio', 'plantillas', 'plantilla_versiones',
            'plantilla_secciones', 'plantilla_campos', 'audit_logs', 'jobs',
        ] as $tabla) {
            if (Schema::hasTable($tabla)) {
                DB::table($tabla)->delete();
            }
        }

        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'historia' => ['id_paciente' => $this->paciente->id],
            'id_servicio' => $this->servicio->id,
            'id_cita' => $this->cita->id,
            'valores' => [
                'fecha_cuidado' => now()->toDateString(),
                'hora_cuidado' => '08:30',
                'cuidado_peinado' => true,
                'cuidados_observacion' => 'Cuidados del turno completos',
            ],
            'detalles' => [
                'turno' => [
                    ['tipo_turno' => 'dia', 'confirmacion_turno' => 'servicio_confirmado', 'observacion' => 'Turno sin novedades'],
                ],
            ],
            'diagnosticos' => [],
            'diagnosticos_cif' => [],
        ], $extra);
    }

    public function test_registro_final_marca_cita_realizada_y_genera_analisis(): void
    {
        $response = $this->postJson('/api/v1/atenciones/guardar', $this->payload(), $this->headers());

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        $this->cita->refresh();
        $this->assertEquals('Realizada', $this->cita->estado);
        $this->assertNotNull($this->cita->id_analisis);

        $this->assertDatabaseHas('analises', [
            'id' => $this->cita->id_analisis,
            'id_medico' => $this->idProfesional,
        ]);

        $this->assertDatabaseHas('atenciones', [
            'id_analisis' => $this->cita->id_analisis,
            'estado' => 'final',
        ]);
    }

    public function test_borrador_no_marca_cita_ni_genera_analisis(): void
    {
        $response = $this->postJson('/api/v1/atenciones/guardar', $this->payload([
            'estado' => 'borrador',
            'id_cita' => $this->cita->id,
        ]), $this->headers());

        $response->assertStatus(201)
            ->assertJson(['success' => true, 'borrador' => true]);

        $idAtencion = $response->json('ids.Atencion');
        $this->assertNotNull($idAtencion);

        $this->assertDatabaseHas('atenciones', [
            'id' => $idAtencion,
            'estado' => 'borrador',
        ]);
        // Sin análisis espejo (id_analisis NULL)
        $this->assertNull(Atencion::find($idAtencion)->id_analisis);

        // Sin análisis espejo
        $this->assertEquals(0, Analisis::count());

        // La cita sigue pendiente
        $this->cita->refresh();
        $this->assertEquals('Inactiva', $this->cita->estado);

        // El borrador aparece en el listado del propio profesional
        $lista = $this->getJson('/api/v1/atenciones/borradores', $this->headers());
        $lista->assertStatus(200);
        $this->assertTrue(collect($lista->json('data'))->contains(fn ($b) => $b['id'] === (int) $idAtencion));

        // FINALIZAR el borrador: sí marca la cita y crea el análisis
        $final = $this->postJson('/api/v1/atenciones/guardar', $this->payload([
            'estado' => 'final',
            'id_atencion' => $idAtencion,
        ]), $this->headers());

        $final->assertStatus(201)->assertJson(['success' => true]);

        $this->cita->refresh();
        $this->assertEquals('Realizada', $this->cita->estado);
        $this->assertNotNull($this->cita->id_analisis);

        // El borrador quedó descartado (anulado/soft-delete)
        $borrador = Atencion::withTrashed()->find($idAtencion);
        $this->assertNotNull($borrador->deleted_at);
    }

    public function test_borrador_solo_lo_puede_editar_su_creador(): void
    {
        $creado = $this->postJson('/api/v1/atenciones/guardar', $this->payload([
            'estado' => 'borrador',
        ]), $this->headers());
        $creado->assertStatus(201);
        $idAtencion = $creado->json('ids.Atencion');

        // Otro profesional distinto intenta editarlo
        $info2 = InformacionUser::factory()->create();
        $prof2 = Profesional::create([
            'id_profesion' => Profesion::firstOrCreate(['nombre' => 'Enfermeria'], ['codigo' => 'ENF', 'estado' => 1])->id,
            'id_infoUsuario' => $info2->id,
            'zona_laboral' => 'Urbana',
            'departamento_laboral' => 'Bogota',
            'municipio_laboral' => 'Bogota',
            'estado' => 1,
        ]);
        $user2 = User::create([
            'id_empresa' => $this->ensureEmpresaId1()->id,
            'id_infoUsuario' => $info2->id,
            'correo' => 'profesional2@test.com',
            'contraseña' => \Hash::make('password123'),
            'rol' => 'Profesional',
            'estado' => 1,
        ]);
        $token2 = $this->loginAs($user2);
        $login2 = $this->postJson('/api/v1/login', ['correo' => $user2->correo, 'contrase + [string][char]0x00F1 + ' => 'password123']);
        var_dump(['login2' => $login2->json(), 'user2correo' => $user2->correo]);
        var_dump(['token2_len' => strlen((string)$token2), 'perfil2' => $this->postJson('/api/v1/miPerfil', [], $this->authHeaders($token2))->json('data.user.id') ?? $this->postJson('/api/v1/miPerfil', [], $this->authHeaders($token2))->json()]);

        $edicion = $this->postJson('/api/v1/atenciones/guardar', $this->payload([
            'estado' => 'borrador',
            'id_atencion' => $idAtencion,
        ]), $this->authHeaders($token2));

$borradorDb = Atencion::withTrashed()->find($idAtencion);
        var_dump(['idAtencion' => $idAtencion, 'created_by' => $borradorDb?->created_by, 'estado' => $borradorDb?->estado, 'user2_id' => $user2->id, 'user2_rol' => $user2->rol]);
$creadoDump = $creado->json();
        var_dump(['creado' => $creadoDump]);
        var_dump($edicion->json());
        $edicion->assertStatus(403);
    }

    public function test_cita_de_otro_profesional_es_rechazada(): void
    {
        // Cita de OTRO profesional sobre el mismo paciente
        $info2 = InformacionUser::factory()->create();
        $prof2 = Profesional::create([
            'id_profesion' => Profesion::firstOrCreate(['nombre' => 'Enfermeria'], ['codigo' => 'ENF', 'estado' => 1])->id,
            'id_infoUsuario' => $info2->id,
            'zona_laboral' => 'Urbana',
            'departamento_laboral' => 'Bogota',
            'municipio_laboral' => 'Bogota',
            'estado' => 1,
        ]);
        $user2 = User::create([
            'id_empresa' => $this->ensureEmpresaId1()->id,
            'id_infoUsuario' => $info2->id,
            'correo' => 'profesional3@test.com',
            'contraseña' => \Hash::make('password123'),
            'rol' => 'Profesional',
            'estado' => 1,
        ]);
        $citaAjena = Cita::create([
            'id_paciente' => $this->paciente->id,
            'id_medico' => $prof2->id,
            'id_servicio' => $this->servicio->id,
            'motivo' => 'Cita de otro profesional',
            'fecha' => now()->toDateString(),
            'hora' => '09:00:00',
            'estado' => 'Inactiva',
        ]);

        $response = $this->postJson('/api/v1/atenciones/guardar', $this->payload([
            'id_cita' => $citaAjena->id,
        ]), $this->headers());

        $response->assertStatus(403);
    }
}
