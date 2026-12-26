<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\ListCustomFormEntries;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CandidateSubmittedPdfDownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $candidate;

    private CustomForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->candidate = User::query()->forceCreate([
            'registration_type' => 'student', 'name' => 'PDF candidate', 'username' => 'pdf-candidate',
            'password' => 'password', 'date_of_birth' => '2000-01-01', 'is_active' => true,
        ]);
        $this->candidate->assignRole(Role::findOrCreate('candidate', 'web'));
        foreach (['ViewAny', 'View'] as $action) {
            $this->candidate->givePermissionTo(Permission::findOrCreate($action.':CustomFormEntry', 'web'));
        }
        $this->actingAs($this->candidate);
        $this->form = CustomForm::query()->create([
            'name' => 'Submitted application', 'slug' => 'submitted-application-pdf', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    public static function submittedApplications(): array
    {
        return [
            'pending static application' => ['pending', false],
            'pending workflow application' => ['pending', true],
            'approved application' => ['approved', false],
        ];
    }

    #[DataProvider('submittedApplications')]
    public function test_candidate_can_download_submitted_application_without_changing_its_status(string $status, bool $workflow): void
    {
        $entry = $this->entry($status);
        if ($workflow) {
            $entry->forceFill([
                'workflow_snapshot' => ['schema_version' => 2, 'has_workflow' => true, 'stages' => [
                    ['stage_type' => 'form_submission'], ['stage_type' => 'review'],
                ]],
                'data' => [...$entry->data, 'workflow_progress' => [
                    'version' => 1, 'submitted' => true, 'reviewed' => false,
                    'current_index' => 1, 'current_type' => 'review',
                    'completed_at' => ['0' => now()->toIso8601String()], 'finished' => false,
                ]],
            ])->saveQuietly();
        }
        $template = DocumentTemplate::query()->where('type', 'custom_form_'.$this->form->id)->firstOrFail();
        $before = $entry->fresh()->getRawOriginal();
        $this->mock(DocumentRenderer::class, function ($mock) use ($entry, $template): void {
            $mock->shouldReceive('render')->once()->withArgs(
                fn (DocumentTemplate $selected, CustomFormEntry $data): bool => $selected->is($template) && $data->is($entry)
            )->andReturn(new class
            {
                public function output(): string
                {
                    return '%PDF-submitted-application';
                }
            });
        });

        Livewire::test(ListCustomFormEntries::class)
            ->assertCanSeeTableRecords([$entry])
            ->assertTableActionVisible('download_pdf', $entry)
            ->callTableAction('download_pdf', $entry)
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('document-'.$entry->id.'.pdf', content: '%PDF-submitted-application');

        $this->assertSame($before, $entry->fresh()->getRawOriginal());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_candidate_cannot_download_a_draft_application(): void
    {
        $entry = $this->entry('draft');
        Livewire::test(ListCustomFormEntries::class)
            ->assertCanSeeTableRecords([$entry])
            ->assertTableActionHidden('download_pdf', $entry);
    }

    public function test_staff_download_still_requires_approval(): void
    {
        $admin = User::query()->forceCreate([
            'registration_type' => 'admin', 'name' => 'PDF admin', 'username' => 'pdf-admin',
            'password' => 'password', 'date_of_birth' => '2000-01-01', 'is_active' => true,
        ]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
        $pending = $this->entry('pending');
        $approved = $this->entry('approved');

        Livewire::test(ListCustomFormEntries::class)
            ->assertCanSeeTableRecords([$pending, $approved])
            ->assertTableActionHidden('download_pdf', $pending)
            ->assertTableActionVisible('download_pdf', $approved);
    }

    private function entry(string $status): CustomFormEntry
    {
        return CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $this->form->id, 'created_by' => $this->candidate->id,
            'review_status' => $status, 'data' => ['registration_status' => $status, 'full_name' => 'PDF candidate'],
        ]);
    }
}
