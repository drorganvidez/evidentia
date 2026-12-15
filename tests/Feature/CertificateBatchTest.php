<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Certificate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class CertificateBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $president;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->president = $this->user('PRESIDENT', ['username' => 'presi', 'name' => 'Elena', 'surname' => 'Presidencia']);
        $this->actingAs($this->president)->withSession(['_token' => 'lote']);
    }

    public function test_preview_classifies_matched_accounts_free_names_and_invalid_rows_from_xlsx(): void
    {
        $ana = $this->user('STUDENT', ['username' => 'anagar', 'name' => 'Ana', 'surname' => 'García']);
        $pedro = $this->user('STUDENT', ['username' => 'pedlop', 'email' => 'pedro@alum.us.es', 'name' => 'Pedro', 'surname' => 'López']);

        $this->xlsx([
            ['uvus', 'correo', 'nombre', 'motivo', 'texto', 'horas', 'fecha'],
            ['AnaGar', '', '', 'colaborar en organización', 'Comité de logística', '2,5', '15/12/2026'],
            ['', 'PEDRO@ALUM.US.ES', 'Pedro L. Ponente', 'impartir taller Docker', '', '1.5', '2026-12-14'],
            ['', '', 'Ada Ponente', 'charla de apertura', 'Ponencia inaugural', '2', '2026-12-10'],
            ['noexiste', '', '', 'motivo cualquiera', '', '1', '2026-12-10'],
            ['', '', 'Sin Motivo', '', '', '-3', 'fecha-mala'],
            ['', '', '', '', '', '', ''],
        ]);

        $this->post(route('certificate.batch.preview'))
            ->assertRedirect(route('certificate.batch'));

        $this->assertSame([], Storage::files('tmp/presi/lote'));
        $this->assertSame(0, Certificate::count());

        $preview = session('certificate_batch_preview');
        $this->assertIsArray($preview);
        $this->assertCount(5, $preview['rows']);
        $this->assertSame(2, $preview['counts']['matched']);
        $this->assertSame(1, $preview['counts']['free']);
        $this->assertSame(2, $preview['counts']['error']);

        $this->assertSame('matched', $preview['rows'][0]['status']);
        $this->assertSame($ana->id, $preview['rows'][0]['user_id']);
        $this->assertSame('Ana García', $preview['rows'][0]['recipient_name']);
        $this->assertSame(2.5, $preview['rows'][0]['hours']);
        $this->assertSame('2026-12-15', $preview['rows'][0]['issued_at']);

        $this->assertSame('matched', $preview['rows'][1]['status']);
        $this->assertSame($pedro->id, $preview['rows'][1]['user_id']);
        $this->assertSame('Pedro L. Ponente', $preview['rows'][1]['recipient_name']);

        $this->assertSame('free', $preview['rows'][2]['status']);
        $this->assertNull($preview['rows'][2]['user_id']);
        $this->assertSame('Ada Ponente', $preview['rows'][2]['recipient_name']);

        $this->assertSame('error', $preview['rows'][3]['status']);
        $this->assertNotEmpty($preview['rows'][3]['errors']);

        $this->assertSame('error', $preview['rows'][4]['status']);
        $this->assertGreaterThanOrEqual(3, count($preview['rows'][4]['errors']));

        $this->get(route('certificate.batch'))
            ->assertOk()
            ->assertSee('Ana García')
            ->assertSee('Ada Ponente')
            ->assertSee('Cuenta')
            ->assertSee('Nombre libre')
            ->assertSee('Error');
    }

    public function test_preview_also_reads_csv_sheets(): void
    {
        $student = $this->user('STUDENT', ['username' => 'lucper', 'name' => 'Lucía', 'surname' => 'Pérez']);

        $csv = "uvus,correo,nombre,motivo,texto,horas,fecha\n"
            ."lucper,,,ganar el concurso de carteles,,1.5,2026-12-12\n"
            .",,Invitada Externa,mesa redonda,Participación,,2026-12-12\n";
        Storage::put('tmp/presi/lote/diplomas.csv', $csv);

        $this->post(route('certificate.batch.preview'))
            ->assertRedirect(route('certificate.batch'));

        $preview = session('certificate_batch_preview');
        $this->assertSame(1, $preview['counts']['matched']);
        $this->assertSame(1, $preview['counts']['free']);
        $this->assertSame(0, $preview['counts']['error']);
        $this->assertSame($student->id, $preview['rows'][0]['user_id']);
    }

    public function test_confirming_a_batch_creates_valid_diplomas_records_one_activity_entry_and_serves_a_zip(): void
    {
        $ana = $this->user('STUDENT', ['username' => 'anagar', 'name' => 'Ana', 'surname' => 'García']);
        $pedro = $this->user('STUDENT', ['username' => 'pedlop', 'email' => 'pedro@alum.us.es', 'name' => 'Pedro', 'surname' => 'López']);

        $this->xlsx([
            ['uvus', 'correo', 'nombre', 'motivo', 'texto', 'horas', 'fecha'],
            ['anagar', '', '', 'organizar las jornadas', 'Gracias', '2', '2026-12-14'],
            ['', 'pedro@alum.us.es', '', 'ganar el hackathon', '', '1,5', '2026-12-14'],
            ['', '', 'Ada Ponente', 'charla de apertura', '', '', '14/12/2026'],
            ['desconocido', '', '', 'fila con error', '', '1', '2026-12-14'],
        ]);

        $this->post(route('certificate.batch.preview'))->assertRedirect(route('certificate.batch'));

        $this->post(route('certificate.batch.confirm'))
            ->assertRedirect(route('certificate.batch'))
            ->assertSessionHas('success');

        $diplomas = Certificate::orderBy('id')->get();
        $this->assertCount(3, $diplomas);
        $this->assertSame([$ana->id, $pedro->id, null], $diplomas->pluck('user_id')->all());
        $this->assertSame(['Ana García', 'Pedro López', 'Ada Ponente'], $diplomas->pluck('recipient_name')->all());
        foreach ($diplomas as $diploma) {
            $this->assertSame(Certificate::DIPLOMA, $diploma->type);
            $this->assertSame($this->president->id, $diploma->issued_by);
            $this->assertMatchesRegularExpression('/^[2-9A-Z]{4}-[2-9A-Z]{4}-[2-9A-Z]{4}$/', $diploma->code);
        }

        // Exactly one activity log entry for the whole batch
        $this->assertSame(0, ActivityLog::where('action', 'certificate.issued')->count());
        $log = ActivityLog::where('action', 'certificate.batch_issued')->sole();
        $this->assertSame(3, $log->details['count']);
        $this->assertSame(2, $log->details['matched']);
        $this->assertSame(1, $log->details['free']);

        // ZIP download contains one valid PDF per emitted diploma
        $response = $this->get(route('certificate.batch.zip'))->assertOk();
        $zipPath = $response->getFile()->getPathname();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $this->assertSame(3, $zip->numFiles);
        foreach ($diplomas as $diploma) {
            $content = $zip->getFromName($diploma->fileName());
            $this->assertIsString($content, 'Missing PDF in ZIP: '.$diploma->fileName());
            $this->assertStringStartsWith('%PDF', $content);
        }
        $zip->close();
    }

    public function test_without_a_sheet_or_without_valid_rows_nothing_is_created(): void
    {
        $this->post(route('certificate.batch.preview'))
            ->assertSessionHas('error');

        $this->post(route('certificate.batch.confirm'))
            ->assertSessionHas('error');

        $this->xlsx([
            ['uvus', 'motivo', 'fecha'],
            ['fantasma', '', 'no-fecha'],
        ]);
        $this->post(route('certificate.batch.preview'))->assertRedirect(route('certificate.batch'));
        $this->post(route('certificate.batch.confirm'))->assertSessionHas('error');

        $this->assertSame(0, Certificate::count());
        $this->assertSame(0, ActivityLog::where('action', 'certificate.batch_issued')->count());
        $this->get(route('certificate.batch.zip'))->assertNotFound();
    }

    public function test_only_the_management_can_use_batch_diplomas_and_index_offers_the_button(): void
    {
        $this->get(route('certificate.index'))
            ->assertOk()
            ->assertSee(route('certificate.batch'), false)
            ->assertSee('Emitir en lote');

        $this->actingAs($this->user('LECTURE'))
            ->get(route('certificate.batch'))
            ->assertOk();

        $this->actingAs($this->user('STUDENT'));
        $this->get(route('certificate.batch'))->assertNotFound();
        $this->post(route('certificate.batch.preview'))->assertNotFound();
        $this->post(route('certificate.batch.confirm'))->assertNotFound();
        $this->get(route('certificate.batch.zip'))->assertNotFound();
    }

    private function xlsx(array $rows): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($spreadsheet))->save($path);
        Storage::put('tmp/presi/lote/diplomas.xlsx', file_get_contents($path));
        unlink($path);
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('rol', $role)->first() ?? Role::forceCreate(['rol' => $role, 'slug' => strtolower($role)]));

        return $user;
    }
}
