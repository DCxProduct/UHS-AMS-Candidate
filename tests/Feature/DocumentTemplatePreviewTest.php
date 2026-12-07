<?php

namespace Tests\Feature;

use App\Models\User;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Pages\EditDocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Pages\ListDocumentTemplates;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use Chanthoeun\FilamentDocumentBuilder\Support\PdfPreviewImages;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentTemplatePreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $this->operator = User::query()->forceCreate([
            'name' => 'Template editor',
            'username' => 'template-editor',
            'email' => 'template-editor@example.test',
            'password' => 'test-password',
            'date_of_birth' => '2000-01-01',
            'registration_type' => 'admin',
            'is_active' => true,
        ]);
        foreach (['ViewAny', 'Update', 'Delete'] as $action) {
            $this->operator->givePermissionTo(Permission::findOrCreate($action.':DocumentTemplate', 'web'));
        }
        $this->actingAs($this->operator);
    }

    public static function previewLocations(): array
    {
        return ['edit header' => [true], 'list row' => [false]];
    }

    #[DataProvider('previewLocations')]
    public function test_preview_downloads_the_selected_saved_template_without_modifying_it(bool $edit): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('PreviewPdf:DocumentTemplate', 'web'));
        $template = $this->template();
        $before = $template->refresh()->getRawOriginal();
        $this->mock(DocumentRenderer::class, function ($mock) use ($template): void {
            $mock->shouldReceive('renderPreview')->once()
                ->withArgs(fn (DocumentTemplate $record, User $sample): bool => $record->is($template)
                    && $record->content === '<p>Saved template</p>' && $sample->is($this->operator))
                ->andReturn(new class
                {
                    public function output(): string
                    {
                        return '%PDF-template-preview';
                    }
                });
        });

        if ($edit) {
            Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
                ->assertActionVisible('preview_pdf')->assertActionVisible('delete')
                ->callAction('preview_pdf')->assertHasNoActionErrors()
                ->assertFileDownloaded('preview.pdf', content: '%PDF-template-preview');
        } else {
            Livewire::test(ListDocumentTemplates::class)
                ->assertTableActionVisible('preview_pdf', $template)
                ->callTableAction('preview_pdf', $template)->assertHasNoTableActionErrors()
                ->assertFileDownloaded('preview.pdf', content: '%PDF-template-preview');
        }

        $this->assertSame($before, $template->fresh()->getRawOriginal());
    }

    public function test_preview_requires_its_existing_permission_on_both_pages(): void
    {
        $template = $this->template();
        $this->mock(DocumentRenderer::class, fn ($mock) => $mock->shouldNotReceive('renderPreview'));

        Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
            ->assertActionHidden('preview_pdf')->assertActionVisible('delete');
        Livewire::test(ListDocumentTemplates::class)
            ->assertTableActionHidden('preview_pdf', $template);
    }

    #[DataProvider('previewLocations')]
    public function test_a_template_can_be_previewed_without_any_candidate_records(bool $edit): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('PreviewPdf:DocumentTemplate', 'web'));
        $template = $this->template();
        $template->update(['model_class' => CustomFormEntry::class, 'content' => '<p>Candidate: {{ data.first_name_kh }}</p>']);
        $before = $template->fresh()->getRawOriginal();
        $this->assertDatabaseCount('custom_form_entries', 0);
        $this->mock(DocumentRenderer::class, function ($mock) use ($template): void {
            $mock->shouldReceive('renderPreview')->once()
                ->withArgs(fn (DocumentTemplate $record, array $data): bool => $record->is($template) && $data === [])
                ->andReturn(new class
                {
                    public function output(): string
                    {
                        return '%PDF-empty-layout-preview';
                    }
                });
        });

        if ($edit) {
            Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
                ->callAction('preview_pdf')->assertHasNoActionErrors()
                ->assertFileDownloaded('preview.pdf', content: '%PDF-empty-layout-preview');
        } else {
            Livewire::test(ListDocumentTemplates::class)
                ->callTableAction('preview_pdf', $template)->assertHasNoTableActionErrors()
                ->assertFileDownloaded('preview.pdf', content: '%PDF-empty-layout-preview');
        }

        $this->assertSame($before, $template->fresh()->getRawOriginal());
        $this->assertDatabaseCount('custom_form_entries', 0);
    }

    public static function formSampleCases(): array
    {
        return ['matching application exists' => [true], 'only another form has applications' => [false]];
    }

    #[DataProvider('formSampleCases')]
    public function test_candidate_samples_are_taken_only_from_the_templates_form(bool $hasMatchingEntry): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('PreviewPdf:DocumentTemplate', 'web'));
        $otherForm = CustomForm::query()->create(['name' => 'Other form', 'slug' => 'other-preview-form', 'is_active' => true]);
        $form = CustomForm::query()->create(['name' => 'Template form', 'slug' => 'template-preview-form', 'is_active' => true]);
        CustomFormEntry::query()->forceCreate(['custom_form_id' => $otherForm->id, 'created_by' => $this->operator->id, 'data' => ['first_name_kh' => 'Other form candidate']]);
        $entry = $hasMatchingEntry
            ? CustomFormEntry::query()->forceCreate(['custom_form_id' => $form->id, 'created_by' => $this->operator->id, 'data' => ['first_name_kh' => 'Matching candidate']])
            : null;
        $template = $this->template();
        $template->update(['model_class' => CustomFormEntry::class, 'custom_form_id' => $form->id]);
        $before = CustomFormEntry::query()->get()->map->getRawOriginal()->all();
        $this->mock(DocumentRenderer::class, function ($mock) use ($entry): void {
            $mock->shouldReceive('renderPreview')->once()
                ->withArgs(fn (DocumentTemplate $record, array|CustomFormEntry $sample): bool => $entry ? $sample instanceof CustomFormEntry && $sample->is($entry) : $sample === [])
                ->andReturn(new class
                {
                    public function output(): string
                    {
                        return '%PDF-scoped-preview';
                    }
                });
        });
        Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
            ->callAction('preview_pdf')->assertHasNoActionErrors()
            ->assertFileDownloaded('preview.pdf', content: '%PDF-scoped-preview');
        $this->assertSame($before, CustomFormEntry::query()->get()->map->getRawOriginal()->all());
    }

    public function test_real_layout_preview_downloads_even_when_no_candidate_application_exists(): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('PreviewPdf:DocumentTemplate', 'web'));
        $template = $this->template();
        $template->update([
            'model_class' => CustomFormEntry::class,
            'content' => '<h2 style="font-family:Khmer OS Siemreap">ព័ត៌មានបេក្ខជន</h2><p>{{ data.first_name_kh }} {{ data.last_name_kh }}</p>',
        ]);
        $before = $template->fresh()->getRawOriginal();

        Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
            ->callAction('preview_pdf')->assertHasNoActionErrors()->assertFileDownloaded('preview.pdf');

        $this->assertDatabaseCount('custom_form_entries', 0);
        $this->assertSame($before, $template->fresh()->getRawOriginal());
    }

    public function test_missing_model_keeps_the_existing_warning_and_does_not_render_a_pdf(): void
    {
        $this->operator->givePermissionTo(Permission::findOrCreate('PreviewPdf:DocumentTemplate', 'web'));
        $template = $this->template();
        $template->update(['model_class' => null]);
        $this->mock(DocumentRenderer::class, fn ($mock) => $mock->shouldNotReceive('renderPreview'));

        Livewire::test(EditDocumentTemplate::class, ['record' => $template->id])
            ->callAction('preview_pdf')->assertHasNoActionErrors()
            ->assertNotified(__('filament-document-builder::document-builder.labels.no_model_selected_title'));
    }

    public function test_preview_resolves_local_images_and_preserves_external_and_embedded_sources(): void
    {
        config(['app.url' => 'https://ams.example.test']);
        $path = public_path('images/UHS_logo.png');
        $this->assertFileExists($path);
        $external = '<img src="https://cdn.example.test/logo.png">';
        $otherPort = '<img src="https://ams.example.test:8443/logo.png">';
        $embedded = '<img src="data:image/png;base64,inline">';
        $file = '<img src="file://'.$path.'">';
        $source = '<img width="78" height="78" src="/images/UHS_logo.png?v=2">'
            .'<img src="https://ams.example.test/images/UHS_logo.png">'
            .$external.$otherPort.$embedded.$file;

        $actual = PdfPreviewImages::prepare($source);

        $this->assertStringContainsString('<img width="78" height="78" src="file://'.$path.'">', $actual);
        $this->assertSame(3, substr_count($actual, 'src="file://'.$path.'"'));
        foreach ([$external, $otherPort, $embedded, $file] as $unchanged) {
            $this->assertStringContainsString($unchanged, $actual);
        }
        $this->assertSame($actual, PdfPreviewImages::prepare($actual));
    }

    public function test_missing_images_and_expired_upload_links_never_make_requests_to_the_application(): void
    {
        config(['app.url' => 'http://127.0.0.1:8000']);
        $source = '<p>Keep this content</p><img width="78" height="78" src="/livewire-abcd/preview-file/missing.png?expires=1&amp;signature=expired">'
            .'<img src="http://127.0.0.1:8000/storage/missing.png">'
            .'<img src="'.public_path('storage/missing.png').'">'
            .'<img src="/%2e%2e/.env">';

        $actual = PdfPreviewImages::prepare($source);

        $this->assertSame(4, substr_count($actual, 'src="file://'.public_path('__missing_pdf_preview_image__').'"'));
        $this->assertStringContainsString('<p>Keep this content</p><img width="78" height="78"', $actual);
        $this->assertStringNotContainsString('preview-file', $actual);
    }

    public static function renderingModes(): array
    {
        return ['preview' => ['renderPreview'], 'download' => ['render'], 'bulk download' => ['renderMultiple']];
    }

    #[DataProvider('renderingModes')]
    public function test_real_pdf_with_missing_images_completes_in_a_web_request_context_without_saving(string $method): void
    {
        $template = $this->template();
        $template->update(['content' => '<p>Preview</p><img src="/livewire-abcd/preview-file/missing.png?expires=1" width="78" height="78">']);
        $before = $template->refresh()->getRawOriginal();
        $host = $_SERVER['HTTP_HOST'] ?? null;
        $script = $_SERVER['SCRIPT_NAME'] ?? null;

        try {
            $_SERVER['HTTP_HOST'] = '127.0.0.1:8000';
            $_SERVER['SCRIPT_NAME'] = '/index.php';
            $data = $method === 'renderMultiple' ? [$this->operator] : [];
            $pdf = app(DocumentRenderer::class)->{$method}($template, $data);
            $this->assertStringStartsWith('%PDF-', $pdf->output());
            $this->assertEquals(2, $pdf->getMpdf()->curlTimeout);
            $this->assertEquals(5, $pdf->getMpdf()->curlExecutionTimeout);
        } finally {
            if ($host === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $host;
            }
            if ($script === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $script;
            }
        }

        $this->assertSame($before, $template->fresh()->getRawOriginal());
        $this->assertSame($before['page_settings'], $template->getRawOriginal('page_settings'));
    }

    private function template(): DocumentTemplate
    {
        return DocumentTemplate::query()->create([
            'name' => 'Preview test',
            'model_class' => User::class,
            'content' => '<p>Saved template</p>',
            'page_settings' => ['format' => 'A4'],
        ]);
    }
}
