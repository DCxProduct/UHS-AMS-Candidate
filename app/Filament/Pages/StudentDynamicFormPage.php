<?php

namespace App\Filament\Pages;

use App\Filament\Actions\PreviewCandidateFormAction;
use App\Filament\Concerns\StudentOnly;
use App\Models\CandidateSubmitPopupSetting;
use App\Support\AuditLogger;
use App\Support\CandidateApplicationContext;
use App\Support\CandidateFormEntryLimit;
use App\Support\CandidateFormPdfPreview;
use App\Support\ClosingDateWorkflow;
use App\Support\NotificationLanguage;
use App\Support\ProfileFormData;
use App\Support\StudentDynamicFormSchema;
use App\Support\SubmissionNextSteps;
use App\Support\WorkflowActionFeedback;
use App\Support\WorkflowButtons;
use App\Support\WorkflowEntrySnapshot;
use App\Support\WorkflowStageProgression;
use App\Support\WorkflowSubmissionMessages;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;

class StudentDynamicFormPage extends Page implements HasForms
{
    use InteractsWithForms;
    use StudentOnly;

    protected string $view = 'filament.pages.student-dynamic-form-page';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'student-form/{slug}';

    public ?array $data = [];

    public CustomForm $customForm;

    public array $sections = [];

    public int $activeSectionIndex = 0;

    protected ?CustomFormEntry $submittedEntry = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (($user?->registration_type !== 'student')) {
            return false;
        }

        return $user->can('ViewAny:CustomFormEntry')
            || $user->can('Create:CustomFormEntry');
    }

    public function mount(string $slug): void
    {
        $this->customForm = $this->findActiveForm($slug);
        $this->authorizeApplicationForm();

        $workflow = ClosingDateWorkflow::checkByCustomFormId((int) $this->customForm->id);

        if (ClosingDateWorkflow::shouldShowNotOpenNotice($this->customForm->id)) {
            $this->redirect(\App\Filament\Student\Pages\FormNotOpen::getUrl(['form' => $this->customForm->id]));

            return;
        }

        if ($workflow['show_contact'] ?? false) {
            $this->redirect('/contact-us?form_id='.$this->customForm->id, navigate: false);

            return;
        }

        if (! ($workflow['can_open_form'] ?? $workflow['can_submit'] ?? true)) {
            abort(403, $workflow['message'] ?? __('app.form_not_open_message'));
        }

        if (CandidateFormEntryLimit::existing($this->customForm->getKey())) {
            $this->redirect($this->listUrl());

            return;
        }

        $this->sections = $this->loadSections();

        if (count($this->sections) === 0) {
            $this->sections = [
                [
                    'id' => null,
                    'label' => $this->getTranslatedFormName(),
                ],
            ];
        }

        $this->data = [];

        $this->data = app(ProfileFormData::class)->prefillDataForForm($this->customForm->id, []);

        $this->form->fill($this->data);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(
                app(StudentDynamicFormSchema::class)->build(
                    $this->customForm,
                    $this->getActiveSectionId()
                )
            )
            ->statePath('data')
            ->columns(12);
    }

    protected function getHeaderActions(): array
    {
        return [PreviewCandidateFormAction::make(
            fn () => $this->customForm ?? null,
            fn (): array => CandidateFormPdfPreview::formState($this->form),
        )];
    }

    public function setSection(int $index): void
    {
        $this->data = array_merge(
            $this->data ?? [],
            $this->form->getState()
        );

        $this->activeSectionIndex = $index;

        $this->form->fill($this->data);
    }

    public function previousSection(): void
    {
        $this->data = array_merge(
            $this->data ?? [],
            $this->form->getState()
        );

        if ($this->activeSectionIndex > 0) {
            $this->activeSectionIndex--;
        }

        $this->form->fill($this->data);
    }

    public function nextSection(): void
    {
        $this->data = array_merge(
            $this->data ?? [],
            $this->form->getState()
        );

        if ($this->activeSectionIndex < count($this->sections) - 1) {
            $this->activeSectionIndex++;

            $this->form->fill($this->data);

            return;
        }

        $this->save();
    }

    public function save(): void
    {
        $workflow = ClosingDateWorkflow::checkByCustomFormId((int) $this->customForm->id);

        if ($workflow['show_contact'] ?? false) {
            $this->redirect('/contact-us?form_id='.$this->customForm->id, navigate: false);

            return;
        }

        if (! ($workflow['can_submit'] ?? true)) {
            Notification::make()
                ->title($workflow['message'] ?? NotificationLanguage::trans('app.form_not_open_message'))
                ->warning()
                ->send();

            return;
        }

        $state = $this->getCleanState();

        if (! $this->hasFormData($state)) {
            Notification::make()
                ->title(NotificationLanguage::trans('app.please_input_data_before_save'))
                ->warning()
                ->send();

            return;
        }

        if (! $this->storeEntry($state)) {
            return;
        }

        $this->resetFormState();

        WorkflowActionFeedback::send(
            Notification::make()->success(),
            $this->submissionFeedbackTitle(),
        );

        $this->redirect(SubmissionNextSteps::redirectUrl($this->submittedEntry) ?? $this->listUrl(), navigate: true);
    }

    public function saveAndCreateAnother(): void
    {
        $workflow = ClosingDateWorkflow::checkByCustomFormId((int) $this->customForm->id);

        if ($workflow['show_contact'] ?? false) {
            $this->redirect('/contact-us?form_id='.$this->customForm->id, navigate: false);

            return;
        }

        if (! ($workflow['can_submit'] ?? true)) {
            Notification::make()
                ->title($workflow['message'] ?? NotificationLanguage::trans('app.form_not_open_message'))
                ->warning()
                ->send();

            return;
        }

        $state = $this->getCleanState();

        if (! $this->hasFormData($state)) {
            Notification::make()
                ->title(NotificationLanguage::trans('app.please_input_data_before_save'))
                ->warning()
                ->send();

            return;
        }

        if (! $this->storeEntry($state)) {
            return;
        }

        $this->resetFormState();

        WorkflowActionFeedback::send(
            Notification::make()->success(),
            $this->submissionFeedbackTitle(),
        );

        if ($nextStepsUrl = SubmissionNextSteps::redirectUrl($this->submittedEntry)) {
            $this->redirect($nextStepsUrl, navigate: true);
        }
    }

    protected function getCleanState(): array
    {
        $state = array_merge(
            $this->data ?? [],
            $this->form->getState()
        );

        return $this->cleanFormState($state);
    }

    protected function storeEntry(array $state): bool
    {
        $this->authorizeApplicationForm();
        $this->submittedEntry = null;
        $state = CandidateApplicationContext::dataForForm($this->customForm, Auth::user(), $state);

        if (! DatabaseSchema::hasTable('custom_form_entries')) {
            Notification::make()
                ->title(NotificationLanguage::trans('app.custom_form_entries_table_not_found'))
                ->danger()
                ->send();

            return false;
        }

        $columns = DatabaseSchema::getColumnListing('custom_form_entries');
        $snapshot = in_array('workflow_snapshot', $columns, true)
            ? WorkflowEntrySnapshot::forForm($this->customForm->id)
            : null;
        $buttonEntry = (new CustomFormEntry)->forceFill([
            'custom_form_id' => $this->customForm->id,
            'workflow_snapshot' => $snapshot,
            'data' => [],
        ]);
        abort_unless(WorkflowButtons::allows($buttonEntry, 'submitted'), 403);

        if (($snapshot['schema_version'] ?? 1) >= 2 && ($snapshot['has_workflow'] ?? false)) {
            $state['registration_status'] = 'pending';
            $state['submitted_at'] = now()->toDateTimeString();
        }

        $payload = [
            'custom_form_id' => $this->customForm->id,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
            'user_id' => Auth::id(),
            'data' => json_encode($state, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (in_array('review_status', $columns, true)) {
            $payload['review_status'] = 'pending';
        }

        if (in_array('workflow_snapshot', $columns, true)) {
            $payload['workflow_snapshot'] = json_encode(
                $snapshot,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        }

        if (in_array('submission_next_steps_snapshot', $columns, true)) {
            $payload['submission_next_steps_snapshot'] = json_encode(
                SubmissionNextSteps::snapshotForForm($this->customForm),
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        }

        $payload = collect($payload)
            ->filter(fn ($value, string $key): bool => in_array($key, $columns, true))
            ->all();

        $entryId = CandidateFormEntryLimit::create($this->customForm->getKey(), fn () => DB::table('custom_form_entries')->insertGetId($payload));

        if ($entryId) {
            $entry = CustomFormEntry::query()->find($entryId);

            if ($entry) {
                $this->submittedEntry = $entry;
                if (WorkflowStageProgression::enabled($entry)) {
                    WorkflowSubmissionMessages::notify($entry);
                }
                AuditLogger::log(
                    action: 'submitted',
                    auditable: $entry,
                    newValues: [
                        'custom_form_id' => $entry->custom_form_id,
                        'review_status' => $entry->review_status,
                    ],
                    description: 'Candidate submitted a dynamic form entry',
                    metadata: ['module' => 'Candidate Dynamic Form'],
                );
            }
        }

        return true;
    }

    public function submissionButton(): array
    {
        $entry = WorkflowButtons::forForm($this->customForm->getKey());

        return [
            'label' => WorkflowButtons::label($entry, 'submitted', __('app.save')),
            'icon' => WorkflowButtons::icon($entry, 'submitted', 'heroicon-o-check-circle'),
            'color' => WorkflowButtons::color($entry, 'submitted', 'warning'),
            'visible' => WorkflowButtons::allows($entry, 'submitted'),
        ];
    }

    private function authorizeApplicationForm(): void
    {
        $this->customForm->refresh();
        abort_unless(CustomFormEntryResource::canCurrentUserAccessForm($this->customForm), 403);

        if (array_key_exists('is_active', $this->customForm->getAttributes())) {
            abort_unless($this->customForm->is_active, 403);
        }

        Gate::authorize('create', [CustomFormEntry::class, $this->customForm]);
    }

    protected function submissionFeedbackTitle(): ?string
    {
        $fallback = NotificationLanguage::trans('app.saved_successfully');

        return $this->submittedEntry
            ? WorkflowActionFeedback::title($this->submittedEntry, 'submission', $fallback)
            : $fallback;
    }

    protected function resetFormState(): void
    {
        $this->activeSectionIndex = 0;
        $this->data = [];
        $this->form->fill([]);
    }

    protected function cleanFormState(array $state): array
    {
        return collect($state)
            ->map(function ($value) {
                if (is_string($value)) {
                    return trim($value);
                }

                if (is_array($value)) {
                    return $this->cleanFormState($value);
                }

                return $value;
            })
            ->filter(fn ($value): bool => filled($value))
            ->all();
    }

    protected function hasFormData(array $state): bool
    {
        foreach ($state as $value) {
            if (is_array($value)) {
                if ($this->hasFormData($value)) {
                    return true;
                }

                continue;
            }

            if (filled($value)) {
                return true;
            }
        }

        return false;
    }

    public function listUrl(): string
    {
        return CustomFormEntryResource::getUrl('index', [
            'custom_form_id' => $this->customForm->id,
        ]);
    }

    public function getActiveSectionId(): ?int
    {
        return $this->sections[$this->activeSectionIndex]['id'] ?? null;
    }

    public function isLastSection(): bool
    {
        return $this->activeSectionIndex >= count($this->sections) - 1;
    }

    public function getTitle(): string
    {
        return __('app.create').' '.$this->getTranslatedFormName();
    }

    public function getHeading(): string
    {
        return __('app.create').' '.$this->getTranslatedFormName();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function submitPopupTitle(): string
    {
        return $this->submitPopupSetting()?->localizedTitle()
            ?: __('app.confirm_submit_data');
    }

    public function isSubmitPopupActive(): bool
    {
        return (bool) ($this->submitPopupSetting()?->is_active ?? true);
    }

    public function submitPopupDescription(): string
    {
        return $this->submitPopupSetting()?->localizedDescription()
            ?: __('app.confirm_submit_data_description');
    }

    public function submitPopupConfirmLabel(): string
    {
        return $this->submitPopupSetting()?->localizedConfirmLabel()
            ?: __('app.save');
    }

    public function submitPopupCancelLabel(): string
    {
        return $this->submitPopupSetting()?->localizedCancelLabel()
            ?: __('app.cancel');
    }

    protected function getTranslatedFormName(): string
    {
        $name = (string) ($this->customForm->name ?? 'Form');

        $slug = (string) (
            $this->customForm->slug
            ?? Str::slug($name)
        );

        $key = 'app.forms_nav.'.$slug;

        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return $name;
    }

    protected function getTranslatedSectionLabel(object $section): string
    {
        $name = (string) (
            $section->name
            ?? $section->field_name
            ?? ''
        );

        $label = (string) (
            $section->label
            ?? $section->name
            ?? $section->field_name
            ?? __('app.section')
        );

        if (filled($name)) {
            $key = 'app.form_sections.'.$name;

            $translated = __($key);

            if ($translated !== $key) {
                return $translated;
            }
        }

        return $this->cleanSectionLabel($label);
    }

    protected function findActiveForm(string $slug): CustomForm
    {
        $query = CustomForm::query()->where('slug', $slug);

        $columns = DatabaseSchema::getColumnListing('custom_forms');

        if (in_array('is_active', $columns, true)) {
            $query->where('is_active', true);
        } elseif (in_array('active', $columns, true)) {
            $query->where('active', true);
        }

        return $query->firstOrFail();
    }

    protected function loadSections(): array
    {
        if (! DatabaseSchema::hasTable('custom_form_fields')) {
            return [];
        }

        $columns = DatabaseSchema::getColumnListing('custom_form_fields');

        $formColumn = $this->firstExistingColumn($columns, [
            'custom_form_id',
            'form_id',
        ]);

        if (! $formColumn) {
            return [];
        }

        $parentColumn = $this->firstExistingColumn($columns, [
            'parent_id',
            'parent_field_id',
            'parent_container_id',
            'container_id',
        ]);

        $sortColumn = $this->firstExistingColumn($columns, [
            'display_order',
            'sort',
            'sort_order',
            'order_column',
            'ordering',
            'position',
        ]);

        $query = DB::table('custom_form_fields')
            ->where($formColumn, $this->customForm->id);

        if ($parentColumn) {
            $query->whereNull($parentColumn);
        }

        if ($sortColumn) {
            $query->orderBy($sortColumn);
        } else {
            $query->orderBy('id');
        }

        $sectionFields = $query->get();

        $wizard = $sectionFields->first(function ($field): bool {
            $type = Str::of((string) ($field->type ?? $field->field_type ?? ''))
                ->lower()
                ->replace('-', '_')
                ->snake()
                ->toString();

            return $type === 'wizard';
        });

        if ($wizard && $parentColumn) {
            $stepQuery = DB::table('custom_form_fields')
                ->where($formColumn, $this->customForm->id)
                ->where($parentColumn, $wizard->id);

            if ($sortColumn) {
                $stepQuery->orderBy($sortColumn);
            } else {
                $stepQuery->orderBy('id');
            }

            $sectionFields = $stepQuery->get();
        }

        return $sectionFields
            ->filter(function ($field): bool {
                $type = Str::of((string) ($field->type ?? $field->field_type ?? ''))
                    ->lower()
                    ->replace('-', '_')
                    ->snake()
                    ->toString();

                return in_array($type, [
                    'section',
                    'fieldset',
                    'container',
                    'group',
                    'heading',
                    'step',
                    'wizard_step',
                ], true);
            })
            ->values()
            ->map(function ($section): array {
                return [
                    'id' => (int) $section->id,
                    'label' => $this->getTranslatedSectionLabel($section),
                ];
            })
            ->all();
    }

    protected function cleanSectionLabel(string $label): string
    {
        return trim(preg_replace('/^[IVX]+\.\s*/i', '', $label) ?? $label);
    }

    protected function submitPopupSetting(): ?CandidateSubmitPopupSetting
    {
        if (! DatabaseSchema::hasTable('candidate_submit_popup_settings')) {
            return null;
        }

        return CandidateSubmitPopupSetting::forCustomFormId($this->customForm->id);
    }

    protected function firstExistingColumn(array $columns, array $names): ?string
    {
        foreach ($names as $name) {
            if (in_array($name, $columns, true)) {
                return $name;
            }
        }

        return null;
    }
}
