<?php

namespace Tests\Feature;

use App\Enums\ProofKind;
use App\Models\Committee;
use App\Models\Evidence;
use App\Models\File;
use App\Models\Proof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentProofsQueryTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Committee $committee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->committee = Committee::create(['name' => 'Programa']);
        $this->student = User::factory()->create();
    }

    public function test_it_lists_the_proofs_of_the_current_version_of_each_own_evidence_drafts_included(): void
    {
        $old = $this->evidence($this->student, 'PENDING', last: false);
        $oldProof = $this->proof($old, 'cartel-v1', 'pdf', 100);
        $current = $this->evidence($this->student, 'PENDING', pointsTo: $old->id);
        $currentProof = $this->proof($current, 'cartel-v2', 'pdf', 200);
        $draftProof = $this->proof($this->evidence($this->student, 'DRAFT'), 'borrador', 'docx', 300);

        $ids = Proof::ofStudent($this->student)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$currentProof->id, $draftProof->id], $ids);
        $this->assertNotContains($oldProof->id, $ids);
    }

    public function test_it_leaves_out_others_evidences_and_the_coauthored_ones(): void
    {
        $other = User::factory()->create();
        $this->proof($this->evidence($other, 'PENDING'), 'de-otro', 'pdf', 10);
        $coauthored = $this->evidence($other, 'ACCEPTED');
        $coauthored->coauthors()->attach($this->student);
        $this->proof($coauthored, 'ajena', 'pdf', 10);

        $this->assertSame(0, Proof::ofStudent($this->student)->count());
    }

    public function test_it_filters_by_kind_ignoring_the_case_of_the_extension(): void
    {
        $evidence = $this->evidence($this->student, 'PENDING');
        $photo = $this->proof($evidence, 'foto', 'JPG', 1);
        $sheet = $this->proof($evidence, 'horas', 'xlsx', 1);
        $slides = $this->proof($evidence, 'charla', 'pptx', 1);
        $zip = $this->proof($evidence, 'fuentes', 'zip', 1);
        $doc = $this->proof($evidence, 'memoria', 'pdf', 1);
        $psd = $this->proof($evidence, 'diseño', 'psd', 1);

        $of = fn (ProofKind $kind) => Proof::ofStudent($this->student)->ofKind($kind)->pluck('id')->all();

        $this->assertSame([$photo->id], $of(ProofKind::Image));
        $this->assertSame([$doc->id], $of(ProofKind::Document));
        $this->assertSame([$sheet->id], $of(ProofKind::Spreadsheet));
        $this->assertSame([$slides->id], $of(ProofKind::Presentation));
        $this->assertSame([$zip->id], $of(ProofKind::Archive));
        $this->assertSame([$psd->id], $of(ProofKind::Other));
    }

    public function test_the_space_adds_the_sizes_of_the_listed_proofs_once_per_file(): void
    {
        $evidence = $this->evidence($this->student, 'ACCEPTED');
        $shared = $this->proof($evidence, 'compartido', 'pdf', 1_000);
        Proof::create(['evidence_id' => $evidence->id, 'file_id' => $shared->file_id]);
        $this->proof($evidence, 'otro', 'png', 500);
        $this->proof($this->evidence($this->student, 'PENDING', last: false), 'antiguo', 'pdf', 9_999);

        $this->assertSame(1_500, Proof::space(Proof::ofStudent($this->student)));
        $this->assertSame(500, Proof::space(Proof::ofStudent($this->student)->ofKind(ProofKind::Image)));
    }

    public function test_the_kind_of_a_file_comes_from_its_extension(): void
    {
        $this->assertSame(ProofKind::Image, (new File(['type' => 'PNG']))->kind());
        $this->assertSame(ProofKind::Spreadsheet, (new File(['type' => 'ods']))->kind());
        $this->assertSame(ProofKind::Other, (new File(['type' => null]))->kind());
        $this->assertSame('Hoja de cálculo', ProofKind::Spreadsheet->label());
    }

    private function evidence(User $user, string $status, bool $last = true, ?int $pointsTo = null): Evidence
    {
        return Evidence::create([
            'title' => 'Evidencia '.$status,
            'description' => '<p>Descripción</p>',
            'hours' => 2,
            'status' => $status,
            'user_id' => $user->id,
            'committee_id' => $this->committee->id,
            'last' => $last,
            'points_to' => $pointsTo,
        ]);
    }

    private function proof(Evidence $evidence, string $name, ?string $type, int $size): Proof
    {
        $file = File::create(['name' => $name, 'type' => $type, 'route' => 'proofs/'.$name.'.'.$type, 'size' => $size]);

        return Proof::create(['evidence_id' => $evidence->id, 'file_id' => $file->id]);
    }
}
