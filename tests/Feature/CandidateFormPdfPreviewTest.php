<?php

namespace Tests\Feature;

use App\Filament\Pages\StudentDynamicFormPage;
use App\Models\ClosingDate;
use App\Models\Role;
use App\Models\User;
use App\Support\CandidateFormPdfPreview;
use App\Support\LocalizedDate;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\CreateCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\EditCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CandidateFormPdfPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $candidate;

    private CustomForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::fake();
        Mail::fake();
        (new ReflectionProperty(CustomForm::class, 'profileFormIdCache'))->setValue(null, []);
        (new ReflectionProperty(CustomFormEntryResource::class, 'formCache'))->setValue(null, []);
        $this->candidate = User::query()->forceCreate([
            'registration_type' => 'student', 'name' => 'Preview candidate', 'username' => 'preview-candidate',
            'password' => 'password', 'date_of_birth' => '2000-01-01', 'is_active' => true,
            'candidate_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $this->candidate->assignRole(Role::findOrCreate('candidate', 'web'));
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $action) {
            $this->candidate->givePermissionTo(Permission::findOrCreate($action.':CustomFormEntry', 'web'));
        }
        $this->actingAs($this->candidate);
        $profile = CustomForm::query()->create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]);
        CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $profile->id, 'created_by' => $this->candidate->id,
            'review_status' => 'pending', 'data' => ['registration_status' => 'submitted'],
        ]);
        $this->form = CustomForm::query()->create([
            'name' => 'Preview application', 'slug' => 'preview-application', 'is_active' => true,
            'allowed_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $this->form->fields()->create(['name' => 'full_name', 'label' => 'Name', 'type' => 'text_input', 'required' => true]);
        $this->form->fields()->create(['name' => 'phone', 'label' => 'Phone', 'type' => 'text_input', 'required' => true]);
        DocumentTemplate::query()->where('type', 'custom_form_'.$this->form->id)->update([
            'content' => '<p>Own form: {{data.full_name}}</p>',
            'extra_data_sources' => json_encode([['variable_name' => 'other_user', 'model_class' => User::class]]),
        ]);
    }

    public static function pages(): array
    {
        return ['create form' => ['create'], 'edit draft' => ['edit'], 'dynamic form' => ['dynamic']];
    }

    #[DataProvider('pages')]
    public function test_candidate_previews_current_incomplete_input_without_saving_or_submitting(string $page): void
    {
        $entry = $page === 'edit' ? $this->draft() : null;
        $before = CustomFormEntry::query()->get()->map->getRawOriginal()->all();
        $templateBefore = DocumentTemplate::query()->get()->map->getRawOriginal()->all();
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview) use ($entry): bool {
            $this->assertSame('custom_form_'.$this->form->id, $template->type);
            $this->assertSame([], $template->extra_data_sources);
            $this->assertFalse($template->page_settings['show_watermark']);
            $this->assertSame('', $template->page_settings['watermark']);
            $this->assertSame($this->candidate->id, $preview->created_by);
            $this->assertSame('Current unsaved name', $preview->data['full_name']);
            $this->assertEmpty($preview->data['phone'] ?? null);
            $this->assertSame($entry !== null, $preview->exists);

            return true;
        });
        $component = match ($page) {
            'create' => Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class),
            'edit' => Livewire::test(EditCustomFormEntry::class, ['record' => $entry->id]),
            'dynamic' => Livewire::test(StudentDynamicFormPage::class, ['slug' => $this->form->slug]),
        };
        $path = $page === 'dynamic' ? 'data.full_name' : 'data.data.full_name';
        $component->assertActionVisible('preview_pdf')->set($path, 'Current unsaved name')
            ->callAction('preview_pdf')->assertHasNoActionErrors()->assertHasNoFormErrors()
            ->assertFileDownloaded('form-'.$this->form->id.'-preview.pdf', content: '%PDF-candidate-preview')
            ->assertSet($path, 'Current unsaved name');
        $this->assertSame($before, CustomFormEntry::query()->get()->map->getRawOriginal()->all());
        $this->assertSame($templateBefore, DocumentTemplate::query()->get()->map->getRawOriginal()->all());
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    #[DataProvider('pages')]
    public function test_preview_date_of_birth_matches_the_downloaded_date_format_without_changing_input(string $page): void
    {
        $this->form->fields()->create(['name' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date_picker']);
        $entry = $page === 'edit' ? $this->draft() : null;
        $before = CustomFormEntry::query()->get()->map->getRawOriginal()->all();
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview): bool {
            $this->assertSame('2026-12-01', $preview->data['date_of_birth']);
            $template->content = '<p>{{data.date_of_birth}}</p>';
            $renderer = new DocumentRenderer;
            $method = new ReflectionMethod($renderer, 'processHtmlContent');
            $download = clone $preview;
            $download->data = array_replace($download->data, ['date_of_birth' => '2026-12-01']);
            $previewHtml = $method->invoke($renderer, $template, $preview);
            $this->assertSame($method->invoke($renderer, $template, $download), $previewHtml);
            $this->assertStringContainsString(LocalizedDate::dayKhmerMonthYear('2026-12-01'), $previewHtml);
            $this->assertStringNotContainsString('14:46', $previewHtml);

            return true;
        });
        $component = match ($page) {
            'create' => Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class),
            'edit' => Livewire::test(EditCustomFormEntry::class, ['record' => $entry->id]),
            'dynamic' => Livewire::test(StudentDynamicFormPage::class, ['slug' => $this->form->slug]),
        };
        $path = $page === 'dynamic' ? 'data.date_of_birth' : 'data.data.date_of_birth';
        $component->set($path, '2026-12-01 14:46:31')->callAction('preview_pdf')
            ->assertHasNoActionErrors()->assertHasNoFormErrors()
            ->assertFileDownloaded('form-'.$this->form->id.'-preview.pdf')
            ->assertSet($path, '2026-12-01 14:46:31');
        $this->assertSame($before, CustomFormEntry::query()->get()->map->getRawOriginal()->all());
    }

    public function test_preview_formats_disabled_date_fields_without_changing_the_submitted_entry(): void
    {
        $this->form->fields()->create(['name' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date_picker']);
        $entry = $this->draft();
        $entry->forceFill(['review_status' => 'pending', 'data' => ['registration_status' => 'pending', 'date_of_birth' => '2026-12-01']])->save();
        $before = $entry->fresh()->getRawOriginal();
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview): bool {
            $this->assertSame('2026-12-01', $preview->data['date_of_birth']);

            return true;
        });

        Livewire::test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertFormFieldIsDisabled('data.date_of_birth')->callAction('preview_pdf')
            ->assertHasNoActionErrors()->assertFileDownloaded();
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
    }

    public function test_nested_dates_use_their_field_casts_and_date_like_text_is_preserved(): void
    {
        $repeater = $this->form->fields()->create(['name' => 'educations', 'label' => 'Education', 'type' => 'repeater']);
        $this->form->fields()->create(['parent_id' => $repeater->id, 'name' => 'graduation_date', 'label' => 'Graduation date', 'type' => 'date_picker']);
        $this->form->fields()->create(['name' => 'reference', 'label' => 'Reference', 'type' => 'text_input']);
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview): bool {
            $this->assertSame('2026-12-01', $preview->data['educations']['row-1']['data']['graduation_date']);
            $this->assertNull($preview->data['educations']['row-2']['data']['graduation_date']);
            $this->assertSame('2026-12-01 14:46:31', $preview->data['reference']);

            return true;
        });

        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->set('data.data.educations', [
                'row-1' => ['data' => ['graduation_date' => '2026-12-01 14:46:31']],
                'row-2' => ['data' => ['graduation_date' => null]],
            ])
            ->set('data.data.reference', '2026-12-01 14:46:31')
            ->callAction('preview_pdf')->assertHasNoActionErrors()->assertHasNoFormErrors()->assertFileDownloaded();
        $this->assertSame(1, CustomFormEntry::query()->count());
    }

    public function test_missing_template_warns_instead_of_using_another_forms_template(): void
    {
        DocumentTemplate::query()->where('type', 'custom_form_'.$this->form->id)->delete();
        $this->mock(DocumentRenderer::class, fn ($mock) => $mock->shouldNotReceive('renderPreview'));
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->callAction('preview_pdf')->assertHasNoFormErrors()
            ->assertNotified(__('candidate_form_preview.template_unavailable'));
        $this->assertSame(1, CustomFormEntry::query()->count());
    }

    public function test_form_access_is_rechecked_when_a_mounted_page_previews(): void
    {
        $component = Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class);
        $this->form->update(['allowed_roles' => ['national_entrance_exam_application_associate']]);
        $this->mock(DocumentRenderer::class, fn ($mock) => $mock->shouldNotReceive('renderPreview'));
        $component->call('mountAction', 'preview_pdf')->assertForbidden();
        $this->assertSame(1, CustomFormEntry::query()->count());
    }

    public function test_a_candidate_cannot_preview_another_candidates_entry(): void
    {
        $other = User::query()->forceCreate(['name' => 'Other candidate', 'username' => 'other-preview', 'password' => 'password', 'date_of_birth' => '2000-01-01']);
        $entry = $this->draft();
        $entry->update(['created_by' => $other->id]);
        $this->expectException(HttpException::class);
        $this->expectExceptionCode(0);
        app(CandidateFormPdfPreview::class)->download($this->form, ['full_name' => 'Forged'], $entry);
    }

    public function test_preview_does_not_load_a_forged_private_image_path(): void
    {
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview): bool {
            $this->assertNull($preview->data['full_name']);
            $this->assertNull($preview->data['rows'][0]['image']);

            return true;
        });
        app(CandidateFormPdfPreview::class)->download($this->form, [
            'full_name' => 'other-candidate/private-photo.png',
            'rows' => [['image' => 'other-candidate/private-photo.jpg']],
        ]);
    }

    public function test_current_temporary_images_and_nested_rows_are_previewed_without_saving_uploads(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->image('photo.png', 12, 12);
        Storage::disk('local')->put('livewire-tmp/photo.png', $file->get());
        $upload = new TemporaryUploadedFile('photo.png', 'local');
        $this->fakePdf(function (DocumentTemplate $template, CustomFormEntry $preview): bool {
            $this->assertStringStartsWith('data:image/png;base64,', $preview->data['photo'][0]);
            $this->assertSame('Current school', $preview->data['educations'][0]['data']['school']);

            return true;
        });

        app(CandidateFormPdfPreview::class)->download($this->form, [
            'photo' => [$upload],
            'educations' => [['data' => ['school' => 'Current school']]],
        ]);

        $this->assertSame(['livewire-tmp/photo.png'], Storage::disk('local')->allFiles());
        $this->assertSame(1, CustomFormEntry::query()->count());
    }

    public function test_staff_do_not_get_the_candidate_preview_action(): void
    {
        $this->candidate->forceFill(['registration_type' => 'admin'])->save();
        $this->assertFalse(CandidateFormPdfPreview::isCandidate());
        $this->expectException(HttpException::class);
        app(CandidateFormPdfPreview::class)->download($this->form, []);
    }

    public function test_preview_rechecks_the_opening_schedule(): void
    {
        ClosingDate::query()->create([
            'name' => 'Not open', 'type' => 'custom_form_'.$this->form->id,
            'status' => 'not_open', 'start_date' => now()->addWeek(), 'end_date' => now()->addMonth(),
        ]);
        $this->expectException(HttpException::class);
        app(CandidateFormPdfPreview::class)->download($this->form, []);
    }

    public function test_a_real_candidate_preview_uses_the_input_and_temporary_image_without_a_watermark(): void
    {
        $data = ['full_name' => 'Candidate current name', 'photo' => 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('photo.png', 12, 12)->get())];
        $preview = (new CustomFormEntry)->forceFill(['custom_form_id' => $this->form->id, 'created_by' => $this->candidate->id, 'data' => $data]);
        $template = DocumentTemplate::query()->where('type', 'custom_form_'.$this->form->id)->firstOrFail();
        $template->extra_data_sources = [];
        $template->page_settings = array_merge($template->page_settings, ['show_watermark' => false, 'watermark' => '']);
        $pdf = app(DocumentRenderer::class)->renderPreview($template, $preview);

        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertFalse($pdf->getMpdf()->showWatermarkText);
        $this->assertNotEmpty($pdf->getMpdf()->images);
        $this->assertSame(1, CustomFormEntry::query()->count());
    }

    private function draft(): CustomFormEntry
    {
        return CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $this->form->id, 'created_by' => $this->candidate->id,
            'review_status' => 'draft', 'data' => ['registration_status' => 'draft', 'full_name' => 'Saved name'],
        ]);
    }

    private function fakePdf(callable $check): void
    {
        $this->mock(DocumentRenderer::class, function ($mock) use ($check): void {
            $mock->shouldReceive('renderPreview')->once()->withArgs($check)->andReturn(new class
            {
                public function output(): string
                {
                    return '%PDF-candidate-preview';
                }
            });
        });
    }
}
