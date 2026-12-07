<?php

namespace Tests\Feature;

use App\Jobs\ExportZipJob;
use App\Models\Eps;
use App\Models\Export;
use App\Models\InformacionUser;
use App\Models\Paciente;
use App\Models\Profesional;
use App\Models\Profesion;
use App\Models\Servicio;
use App\Services\PdfAlmacenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\WithApiUser;

/**
 * Ruta rápida vs cola de POST /api/v1/exportar/async.
 *
 * NOTA DE EJECUCIÓN: usa RefreshDatabase (heredado de TestCase). Ejecutar
 * SOLO contra la base de pruebas dedicada, NUNCA sobre desarrollo/producción.
 */
class ExportarPdfAsyncTest extends TestCase
{
    use WithApiUser;

    private string $token;
    private Servicio $servicio;
    private array $zipsPrevios = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.s3.key' => 'test-key',
            'filesystems.disks.s3.secret' => 'test-secret',
            'filesystems.disks.s3.bucket' => 'test-bucket',
            'filesystems.disks.s3.region' => 'us-east-1',
            'exports.pdf.reutilizar' => true,
            'exports.sync_max_pdf' => 200,
        ]);
        Storage::fake('s3');
        $this->resetDisponibilidad();

        $this->zipsPrevios = File::glob(storage_path('app/*.zip'));

        $this->token = $this->actingAsAdmin();
        $this->servicio = Servicio::factory()->create(['plantilla' => 'Evolucion']);
    }

    protected function tearDown(): void
    {
        // Los ZIPs de la vía rápida no se envían en pruebas: se limpian aquí
        foreach (File::glob(storage_path('app/*.zip')) as $zip) {
            if (!in_array($zip, $this->zipsPrevios, true)) {
                @unlink($zip);
            }
        }

        $this->resetDisponibilidad();
        parent::tearDown();
    }

    /**
     * Crea un análisis con su historia/paciente/profesional de soporte.
     * Se inserta por query builder para no disparar los observers de PDF.
     */
    private function crearAnalisis(bool $almacenado): int
    {
        $eps = Eps::factory()->create();
        $infoPaciente = InformacionUser::factory()->create();
        $paciente = Paciente::factory()->create([
            'id_eps' => $eps->id,
            'id_infoUsuario' => $infoPaciente->id,
        ]);

        $historiaId = DB::table('historia__clinicas')->insertGetId([
            'id_paciente' => $paciente->id,
            'fecha_historia' => now()->format('Y-m-d'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $profesion = Profesion::factory()->create();
        $infoMedico = InformacionUser::factory()->create();
        $profesional = Profesional::factory()->create([
            'id_profesion' => $profesion->id,
            'id_infoUsuario' => $infoMedico->id,
        ]);

        $id = DB::table('analises')->insertGetId([
            'id_historia' => $historiaId,
            'id_medico' => $profesional->id,
            'id_servicio' => $this->servicio->id,
            'motivo' => 'Dolor de cabeza',
            'analisis' => 'Cefalea tensional',
            'tipoAnalisis' => 'Evolucion',
            'observacion' => 'Observacion',
            'tratamiento' => 'Analgesicos',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($almacenado) {
            $almacen = app(PdfAlmacenService::class);
            $clave = $almacen->clave($id);
            Storage::disk('s3')->put($clave, '%PDF-1.4 contenido-de-prueba');
            DB::table('analises')->where('id', $id)->update([
                'pdf_almacenado' => $clave,
                'pdf_almacenado_at' => now(),
            ]);
        }

        return $id;
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'servicio' => 'Evolucion',
            'fechaInicio' => now()->subDay()->format('Y-m-d'),
            'fechaFin' => now()->addDay()->format('Y-m-d'),
        ], $extra);
    }

    public function test_devuelve_zip_directo_cuando_todo_esta_almacenado(): void
    {
        Queue::fake();
        $this->crearAnalisis(true);

        $response = $this->postJson(
            '/api/v1/exportar/async',
            $this->payload(),
            $this->authHeaders($this->token)
        );

        $response->assertStatus(200);
        $this->assertStringContainsString(
            'application/zip',
            (string) $response->headers->get('Content-Type')
        );
        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('Content-Disposition')
        );

        // Sin exportación registrada ni trabajo en cola: todo resolvió en el request
        $this->assertSame(0, Export::count());
        Queue::assertNothingPushed();
    }

    public function test_encola_cuando_falta_algun_pdf(): void
    {
        Queue::fake();
        $this->crearAnalisis(true);
        $this->crearAnalisis(false); // sin PDF en el repositorio

        $response = $this->postJson(
            '/api/v1/exportar/async',
            $this->payload(),
            $this->authHeaders($this->token)
        );

        $response->assertStatus(202);
        $this->assertNotNull($response->json('export_id'));
        Queue::assertPushed(ExportZipJob::class);
    }

    public function test_responde_vacia_sin_registros(): void
    {
        Queue::fake();

        $response = $this->postJson(
            '/api/v1/exportar/async',
            $this->payload(),
            $this->authHeaders($this->token)
        );

        $response->assertStatus(200)
            ->assertJsonPath('estado', 'vacia')
            ->assertJsonPath('export_id', null);

        $this->assertSame(0, Export::count());
        Queue::assertNothingPushed();
    }

    public function test_encola_cuando_supera_el_limite_de_la_via_rapida(): void
    {
        Queue::fake();
        config(['exports.sync_max_pdf' => 1]);

        $this->crearAnalisis(true);
        $this->crearAnalisis(true);

        $response = $this->postJson(
            '/api/v1/exportar/async',
            $this->payload(),
            $this->authHeaders($this->token)
        );

        $response->assertStatus(202);
        Queue::assertPushed(ExportZipJob::class);
        $this->assertSame(1, Export::count());
    }

    private function resetDisponibilidad(): void
    {
        $propiedad = new \ReflectionProperty(PdfAlmacenService::class, 'disponible');
        $propiedad->setAccessible(true);
        $propiedad->setValue(null, null);
    }
}
