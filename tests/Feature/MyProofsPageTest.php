<?php

namespace Tests\Feature;

use App\Models\Committee;
use App\Models\Configuration;
use App\Models\Evidence;
use App\Models\File;
use App\Models\Proof;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MyProofsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $other;

    private Committee $committee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Configuration::forceCreate([
            'upload_evidences_timestamp' => now()->addWeek(),
            'validate_evidences_timestamp' => now()->addWeeks(2),
        ]);
        $this->committee = Committee::create(['name' => 'Programa']);
        $role = Role::forceCreate(['rol' => 'STUDENT', 'slug' => 'student']);
        $this->student = User::factory()->create();
        $this->student->roles()->attach($role);
        $this->other = User::factory()->create();
        $this->other->roles()->attach($role);
    }

    public function test_it_lists_name_kind_size_evidence_and_the_space_taken(): void
    {
        $evidence = $this->evidence($this->student, 'Photocall');
        $this->proof($evidence, 'cartel', 'png', 2 * 1024 * 1024);
        $this->proof($evidence, 'horas', 'xlsx', 512 * 1024);
        $this->proof($this->evidence($this->other, 'Ajena'), 'secreto', 'pdf', 10);

        $response = $this->actingAs($this->student)->get(route('proof.list'));

        $response->assertOk()
            ->assertSee('cartel.png')
            ->assertSee('Imagen')
            ->assertSee('2 MB')
            ->assertSee('horas.xlsx')
            ->assertSee('Hoja de cálculo')
            ->assertSee('Photocall')
            ->assertSee(route('evidence.view', ['id' => $evidence->id]))
            ->assertSee('2,5 MB')
            ->assertSee('2 archivos')
            ->assertDontSee('secreto')
            ->assertDontSee('Ajena');
    }

    public function test_the_type_column_orders_by_kind_not_by_extension(): void
    {
        $evidence = $this->evidence($this->student, 'Mesa');
        $this->proof($evidence, 'acta', 'pdf', 10);
        $this->proof($evidence, 'turnos', 'csv', 10);
        $this->proof($evidence, 'foto', 'png', 10);
        $this->proof($evidence, 'sin-tipo', 'xyz', 10);
        $this->proof($evidence, 'grafico', 'gif', 10);

        $this->actingAs($this->student)->get(route('proof.list', ['sort' => 'kind', 'dir' => 'asc']))
            ->assertOk()
            ->assertSeeInOrder(['grafico.gif', 'foto.png', 'acta.pdf', 'turnos.csv', 'sin-tipo.xyz']);
        $this->get(route('proof.list', ['sort' => 'kind', 'dir' => 'desc']))
            ->assertOk()
            ->assertSeeInOrder(['sin-tipo.xyz', 'turnos.csv', 'acta.pdf', 'foto.png', 'grafico.gif']);
    }

    public function test_it_filters_by_kind_and_keeps_the_total_space(): void
    {
        $evidence = $this->evidence($this->student, 'Charla');
        $this->proof($evidence, 'foto', 'jpg', 1024);
        $this->proof($evidence, 'diapositivas', 'pptx', 3072);

        $response = $this->actingAs($this->student)->get(route('proof.list', ['tipo' => 'presentaciones']));

        $response->assertOk()
            ->assertSee('diapositivas.pptx')
            ->assertDontSee('foto.jpg')
            ->assertSee('Filtrar pruebas por tipo')
            ->assertSee('4 KB')     // the whole space, not only the filtered one
            ->assertSee('3 KB');
    }

    public function test_it_searches_by_file_or_evidence_and_orders_by_size(): void
    {
        $this->proof($this->evidence($this->student, 'Jornadas'), 'pequeño', 'pdf', 10);
        $this->proof($this->evidence($this->student, 'Taller'), 'grande', 'pdf', 9000);

        $this->actingAs($this->student)->get(route('proof.list', ['q' => 'taller']))
            ->assertSee('grande.pdf')->assertDontSee('pequeño.pdf');

        $this->actingAs($this->student)->get(route('proof.list', ['sort' => 'size']))
            ->assertSeeInOrder(['grande.pdf', 'pequeño.pdf']);
        $this->actingAs($this->student)->get(route('proof.list', ['sort' => 'size', 'dir' => 'asc']))
            ->assertSeeInOrder(['pequeño.pdf', 'grande.pdf']);
    }

    public function test_view_and_download_keep_the_permissions_of_the_evidence(): void
    {
        $mine = $this->proof($this->evidence($this->student, 'Mía'), 'mia', 'pdf', 8);
        $theirs = $this->proof($this->evidence($this->other, 'Ajena'), 'ajena', 'pdf', 8);

        $page = $this->actingAs($this->student)->get(route('proof.list'));
        $page->assertSee(route('proof.view', ['id' => $mine->id]))->assertSee(route('proof.download', ['id' => $mine->id]));

        ob_start(); // the download closes the active output buffer
        $this->actingAs($this->student)->get(route('proof.download', ['id' => $mine->id]))->assertOk();
        $this->actingAs($this->student)->get(route('proof.download', ['id' => $theirs->id]))->assertNotFound();
        $this->actingAs($this->student)->get(route('proof.view', ['id' => $theirs->id]))->assertNotFound();
    }

    public function test_a_student_without_proofs_sees_the_empty_state(): void
    {
        $this->actingAs($this->student)->get(route('proof.list'))
            ->assertOk()
            ->assertSee('Aún no has subido pruebas')
            ->assertSee('0 archivos');
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(route('proof.list'))->assertRedirect();
    }

    private function evidence(User $user, string $title): Evidence
    {
        return Evidence::create([
            'title' => $title,
            'description' => '<p>Descripción</p>',
            'hours' => 2,
            'status' => 'PENDING',
            'user_id' => $user->id,
            'committee_id' => $this->committee->id,
            'last' => true,
        ]);
    }

    private function proof(Evidence $evidence, string $name, string $type, int $size): Proof
    {
        $route = 'proofs/'.$evidence->id.'/'.$name.'.'.$type;
        Storage::put($route, str_repeat('x', 8));
        $file = File::create(['name' => $name, 'type' => $type, 'route' => $route, 'size' => $size]);

        return Proof::create(['evidence_id' => $evidence->id, 'file_id' => $file->id]);
    }
}
