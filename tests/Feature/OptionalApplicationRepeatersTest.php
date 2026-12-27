<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\CreateCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\EditCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Schemas\CustomFormEntryForm;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Component;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OptionalApplicationRepeatersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::fake();
        Mail::fake();
        Notification::fake();
        $candidate = User::query()->forceCreate([
            'name' => 'Optional history candidate', 'username' => 'optional-history-candidate',
            'password' => 'password', 'registration_type' => 'student', 'is_active' => true,
            'date_of_birth' => '2000-01-01', 'candidate_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $candidate->assignRole(Role::findOrCreate('candidate', 'web'));
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $action) {
            $candidate->givePermissionTo(Permission::findOrCreate($action.':CustomFormEntry', 'web'));
        }
        $this->actingAs($candidate);
        $profile = CustomForm::query()->create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]);
        CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $profile->id, 'created_by' => $candidate->id,
            'review_status' => 'pending', 'data' => ['registration_status' => 'submitted'],
        ]);
    }

    public static function emptyStates(): array
    {
        return ['missing' => [[]], 'null' => [array_fill_keys(['siblings', 'educations', 'cv_work_history'], null)], 'empty' => [array_fill_keys(['siblings', 'educations', 'cv_work_history'], [])]];
    }

    #[DataProvider('emptyStates')]
    public function test_application_accepts_empty_optional_repeaters(array $initial): void
    {
        $form = $this->application();
        Livewire::test(OptionalApplicationRepeatersFixture::class, ['formId' => $form->id, 'initial' => $initial])
            ->call('submit')->assertHasNoFormErrors();
    }

    #[DataProvider('emptyStates')]
    public function test_candidate_can_submit_an_application_without_history(array $initial): void
    {
        $form = $this->application();
        $page = Livewire::withQueryParams(['form_id' => $form->id])->test(CreateCustomFormEntry::class);
        foreach ($initial as $name => $value) {
            $page->set('data.data.'.$name, $value);
        }
        $page->call('create')->assertHasNoFormErrors();
        $entry = CustomFormEntry::query()->where('custom_form_id', $form->id)->sole();
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $this->assertSame([], $entry->data[$name]);
        }
    }

    #[DataProvider('emptyStates')]
    public function test_candidate_can_clear_history_from_an_existing_draft(array $empty): void
    {
        $form = $this->application();
        $entry = CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $form->id, 'created_by' => auth()->id(), 'review_status' => 'draft',
            'data' => ['registration_status' => 'draft', ...$this->historyRows(1)],
        ]);
        $page = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id]);
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $page->set('data.data.'.$name, $empty[$name] ?? []);
        }
        $page->call('save')->assertHasNoFormErrors();
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $this->assertSame([], $entry->fresh()->data[$name]);
        }
    }

    public static function historySizes(): array
    {
        return ['create four' => ['create', 4], 'create eight' => ['create', 8], 'edit four' => ['edit', 4], 'edit eight' => ['edit', 8]];
    }

    #[DataProvider('historySizes')]
    public function test_application_saves_more_than_three_history_rows(string $operation, int $count): void
    {
        $form = $this->application();
        $entry = $operation === 'edit' ? CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $form->id, 'created_by' => auth()->id(), 'review_status' => 'draft',
            'data' => ['registration_status' => 'draft', ...$this->historyRows(1)],
        ]) : null;
        $page = $entry
            ? Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            : Livewire::withQueryParams(['form_id' => $form->id])->test(CreateCustomFormEntry::class);
        $rows = $this->historyRows($count);
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $page->set('data.data.'.$name, $rows[$name]);
        }
        $repeaters = collect($page->instance()->form->getFlatFields())->keyBy(fn ($field) => $field->getName());
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $this->assertNull($repeaters['data.'.$name]->getMaxItems());
            $this->assertTrue($repeaters['data.'.$name]->isAddable());
        }
        $page->call($entry ? 'save' : 'create')->assertHasNoFormErrors();
        $saved = CustomFormEntry::query()->where('custom_form_id', $form->id)->sole();
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $this->assertCount($count, $saved->data[$name]);
            $this->assertSame('Existing '.$name, $saved->data[$name][$count - 1]['data'][$name.'_name']);
        }
    }

    public function test_profile_repeater_defaults_and_required_validation_are_unchanged(): void
    {
        $form = $this->application();
        CustomForm::query()->where('slug', 'profile')->update(['slug' => 'existing-profile']);
        $form->update(['slug' => 'profile']);
        $form->fields()->where('name', 'siblings')->update(['required' => true]);
        $page = Livewire::test(OptionalApplicationRepeatersFixture::class, ['formId' => $form->id]);
        $repeaters = collect($page->instance()->form->getFlatFields())->keyBy(fn ($field) => $field->getName());
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $this->assertCount(1, $repeaters['data.'.$name]->getDefaultState());
            $this->assertNull($repeaters['data.'.$name]->getMaxItems());
            $page->set('data.data.'.$name, []);
        }
        $page->call('submit')->assertHasFormErrors(['data.siblings' => 'required']);
    }

    private function historyRows(int $count): array
    {
        $data = [];
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $data[$name] = array_fill(0, $count, ['data' => [$name.'_name' => 'Existing '.$name]]);
        }

        return $data;
    }

    private function application(): CustomForm
    {
        $form = CustomForm::query()->create(['name' => 'Application', 'slug' => 'optional-history-application', 'is_active' => true, 'allowed_roles' => ['national_entrance_exam_application_bachelor']]);
        foreach (['siblings', 'educations', 'cv_work_history'] as $name) {
            $section = $form->fields()->create(['name' => $name.'_section', 'label' => $name, 'type' => 'section']);
            $repeater = $form->fields()->create(['name' => $name, 'label' => $name, 'type' => 'repeater', 'parent_id' => $section->id, 'required' => false]);
            foreach (['name', 'start', 'end', 'place', 'position', 'country'] as $child) {
                $form->fields()->create(['name' => $name.'_'.$child, 'label' => $child, 'type' => 'text_input', 'parent_id' => $repeater->id]);
            }
        }

        return $form;
    }
}

class OptionalApplicationRepeatersFixture extends Component implements HasForms
{
    use InteractsWithForms;

    public array $data = [];

    public array $submitted = [];

    public int $form_id;

    public function mount(int $formId, array $initial = []): void
    {
        $this->form_id = $formId;
        $this->form->fill(['custom_form_id' => $formId, 'data' => $initial]);
    }

    public function form(Schema $schema): Schema
    {
        return CustomFormEntryForm::configure($schema->statePath('data'));
    }

    public function submit(): void
    {
        $this->submitted = $this->form->getState();
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
