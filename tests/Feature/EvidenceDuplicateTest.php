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

class EvidenceDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private Role $role;

    private Committee $committee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Configuration::forceCreate([
            'upload_evidences_timestamp' => now()->addWeek(),
            'validate_evidences_timestamp' => now()->addWeeks(2),
        ]);
        $this->role = Role::forceCreate(['rol' => 'STUDENT', 'slug' => 'student']);
        $this->committee = Committee::create(['name' => 'Logística']);
    }

    public function test_author_can_open_duplicate_form_with_copied_fields_and_without_hours_or_proofs(): void
    {
        $author = $this->student();
        $coauthor = $this->student();
        $evidence = $this->evidence($author, 'ACCEPTED');
        $evidence->coauthors()->attach($coauthor->id);

        $proofPath = 'proofs/'.$author->username.'/evidence_'.$evidence->id.'/prueba.pdf';
        Storage::put($proofPath, '%PDF-1.4 prueba');
        $file = File::create(['name' => 'prueba', 'type' => 'pdf', 'route' => $proofPath, 'size' => 15]);
        Proof::create(['evidence_id' => $evidence->id, 'file_id' => $file->id]);

        $response = $this->actingAs($author)->get(route('evidence.duplicate', ['id' => $evidence->id]));
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('Nueva evidencia', $html);
        $this->assertStringContainsString('action="'.route('evidence.draft').'"', $html);
        $this->assertStringContainsString('formaction="'.route('evidence.publish').'"', $html);
        $this->assertStringNotContainsString('name="_id"', $html);
        $this->assertStringContainsString('value="'.$evidence->title.'"', $html);
        $this->assertStringContainsString('Turno de montaje del salón de actos.</textarea>', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$this->committee->id.'"[^>]*selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$coauthor->id.'"[^>]*selected/', $html);
        $this->assertMatchesRegularExpression('/name="hours"[^>]*value=""/', $html);
        $this->assertMatchesRegularExpression('/name="minutes"[^>]*value=""/', $html);
        $this->assertStringNotContainsString('prueba.pdf', $html);
    }

    public function test_saving_a_duplicate_creates_an_independent_evidence(): void
    {
        $author = $this->student();
        $coauthor = $this->student();
        $original = $this->evidence($author, 'ACCEPTED');
        $original->coauthors()->attach($coauthor->id);

        $this->actingAs($author)->get(route('evidence.duplicate', ['id' => $original->id]))->assertOk();

        $this->actingAs($author)->post(route('evidence.draft'), [
            'title' => $original->title,
            'hours' => 1,
            'minutes' => 30,
            'committee' => $original->committee_id,
            'coauthors' => [$coauthor->id],
            'description' => 'Turno de montaje del salón de actos.',
        ])->assertRedirect(route('evidence.list'));

        $this->assertSame(2, Evidence::count());

        $copy = Evidence::whereKeyNot($original->id)->sole();
        $this->assertSame('DRAFT', $copy->status);
        $this->assertNull($copy->points_to);
        $this->assertTrue((bool) $copy->last);
        $this->assertSame([$coauthor->id], $copy->coauthors()->pluck('users.id')->all());

        $original->refresh();
        $this->assertSame('ACCEPTED', $original->status);
        $this->assertTrue((bool) $original->last);
        $this->assertCount(1, $copy->flowEvidences());
        $this->assertCount(1, $original->flowEvidences());
    }

    public function test_another_student_or_coauthor_cannot_duplicate_someone_elses_evidence(): void
    {
        $author = $this->student();
        $coauthor = $this->student();
        $other = $this->student();
        $evidence = $this->evidence($author, 'PENDING');
        $evidence->coauthors()->attach($coauthor->id);

        $this->actingAs($other)->get(route('evidence.duplicate', ['id' => $evidence->id]))->assertNotFound();
        $this->actingAs($coauthor)->get(route('evidence.duplicate', ['id' => $evidence->id]))->assertNotFound();

        $coauthorView = $this->actingAs($coauthor)->get(route('evidence.view', ['id' => $evidence->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('evidence.duplicate', ['id' => $evidence->id]), $coauthorView);
    }

    public function test_cannot_duplicate_when_upload_deadline_is_closed(): void
    {
        $author = $this->student();
        $evidence = $this->evidence($author, 'PENDING');
        Configuration::query()->update(['upload_evidences_timestamp' => now()->subMinute()]);

        $this->actingAs($author)->get(route('evidence.duplicate', ['id' => $evidence->id]))->assertNotFound();

        $listHtml = $this->actingAs($author)->get(route('evidence.list'))->assertOk()->getContent();
        $viewHtml = $this->actingAs($author)->get(route('evidence.view', ['id' => $evidence->id]))->assertOk()->getContent();
        $duplicateUrl = route('evidence.duplicate', ['id' => $evidence->id]);

        $this->assertStringNotContainsString($duplicateUrl, $listHtml);
        $this->assertStringNotContainsString($duplicateUrl, $viewHtml);
    }

    public function test_list_and_detail_show_duplicate_action_for_author_while_upload_is_open(): void
    {
        $author = $this->student();
        $evidence = $this->evidence($author, 'PENDING');
        $duplicateUrl = route('evidence.duplicate', ['id' => $evidence->id]);

        $listHtml = $this->actingAs($author)->get(route('evidence.list'))->assertOk()->getContent();
        $viewHtml = $this->actingAs($author)->get(route('evidence.view', ['id' => $evidence->id]))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.$duplicateUrl.'"', $listHtml);
        $this->assertStringContainsString('href="'.$duplicateUrl.'"', $viewHtml);
    }

    private function student(): User
    {
        $student = User::factory()->create();
        $student->roles()->attach($this->role);

        return $student;
    }

    private function evidence(User $student, string $status): Evidence
    {
        return Evidence::create([
            'title' => 'Turno de montaje',
            'description' => '<p>Turno de montaje del salón de actos.</p>',
            'hours' => 2.5,
            'status' => $status,
            'user_id' => $student->id,
            'committee_id' => $this->committee->id,
        ]);
    }
}
