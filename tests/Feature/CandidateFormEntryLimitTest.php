<?php

namespace Tests\Feature;

use App\Filament\Pages\StudentDynamicFormPage;
use App\Models\ClosingDate;
use App\Models\Role;
use App\Models\User;
use App\Support\ApplicationMenuRecordStorage;
use App\Support\CandidateFormEntryLimit;
use App\Support\MenuRecordVisibility;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\CreateCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\EditCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\ListCustomFormEntries;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CandidateFormEntryLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $candidate;

    private CustomForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::preventStrayRequests();
        Http::fake();
        Mail::fake();
        (new ReflectionProperty(CustomForm::class, 'profileFormIdCache'))->setValue(null, []);
        (new ReflectionProperty(CustomFormEntryResource::class, 'formCache'))->setValue(null, []);
        $this->candidate = User::query()->forceCreate([
            'name' => 'Single entry candidate', 'username' => 'single-entry', 'password' => 'password',
            'date_of_birth' => '2000-01-01', 'registration_type' => 'student', 'is_active' => true,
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
        $this->form = $this->form('one-entry-application');
    }

    public static function statuses(): array
    {
        return array_map(fn ($status): array => [$status], ['draft', 'pending', 'accepted', 'approved', 'passed', 'rejected', 'failed', 'cancelled']);
    }

    #[DataProvider('statuses')]
    public function test_create_button_is_hidden_after_any_entry_exists(string $status): void
    {
        $entry = $this->entry($status);
        $before = $entry->fresh()->getRawOriginal();
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)->assertSuccessful()
            ->assertActionHidden('create');
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
    }

    public static function deletedStatuses(): array
    {
        return [['draft'], ['pending']];
    }

    #[DataProvider('deletedStatuses')]
    public function test_create_returns_after_list_deletion_and_creates_a_fresh_entry_without_changing_history(string $status): void
    {
        $entry = $this->entry($status);
        $list = Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)
            ->assertActionHidden('create')->assertCanSeeTableRecords([$entry]);
        $this->assertSame(1, ApplicationMenuRecordStorage::clear(CustomFormEntry::query()->whereKey($entry->id)));
        $archived = $entry->fresh()->getRawOriginal();
        $this->assertNotNull($archived['form_entries_deleted_at']);

        $list->call('$refresh')->assertActionVisible('create')->assertCanNotSeeTableRecords([$entry]);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->assertNoRedirect()->assertSet('draftEntryId', null)
            ->set('data.data.full_name', 'New application after deletion')->call('create')->assertHasNoFormErrors();

        $this->assertSame(2, $this->entryQuery()->count());
        $active = MenuRecordVisibility::visible($this->entryQuery(), CustomFormEntryResource::HIDDEN_FLAG)->sole();
        $this->assertNotSame($entry->id, $active->id);
        $this->assertSame('New application after deletion', $active->data['full_name']);
        $this->assertSame($archived, $entry->fresh()->getRawOriginal());
        $this->assertDatabaseMissing(ApplicationMenuRecordStorage::TABLE, ['id' => $entry->id]);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)->assertActionHidden('create');
    }

    public static function clearedEntryMarkers(): array
    {
        return [['timestamp'], ['legacy flag'], ['missing membership'], ['physical deletion']];
    }

    #[DataProvider('clearedEntryMarkers')]
    public function test_all_application_deletion_states_allow_creation_again(string $marker): void
    {
        $entry = $this->entry('pending');
        match ($marker) {
            'timestamp' => DB::table('custom_form_entries')->where('id', $entry->id)->update(['form_entries_deleted_at' => now()]),
            'legacy flag' => $entry->update(['data' => [...$entry->data, 'hidden_from_form_entries' => true]]),
            'missing membership' => DB::table(ApplicationMenuRecordStorage::TABLE)->where('id', $entry->id)->delete(),
            'physical deletion' => $entry->delete(),
        };

        $this->assertNull(CandidateFormEntryLimit::existing($this->form->id));
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)
            ->assertSuccessful()->assertActionVisible('create');
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->assertNoRedirect()->assertSet('draftEntryId', null);
    }

    public function test_search_filters_and_other_menu_deletions_do_not_allow_duplicates(): void
    {
        $entry = $this->entry('pending');
        MenuRecordVisibility::clearRecords(CustomFormEntry::query()->whereKey($entry->id), 'hidden_from_payment_status_lists');
        $this->assertSame($entry->id, CandidateFormEntryLimit::existing($this->form->id)?->id);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)
            ->searchTable('No matching application')->assertCanNotSeeTableRecords([$entry])->assertActionHidden('create');
    }

    public function test_create_stays_visible_for_an_empty_form_and_is_independent_of_other_candidates_and_forms(): void
    {
        $other = User::query()->forceCreate(['name' => 'Other', 'username' => 'other-single-entry', 'password' => 'password', 'date_of_birth' => '2000-01-01']);
        $this->entry('pending')->update(['created_by' => $other->id]);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)->assertSuccessful()->assertActionVisible('create');
        $secondForm = $this->form('another-application');
        $this->entry('pending');
        Livewire::withQueryParams(['form_id' => $secondForm->id])->test(ListCustomFormEntries::class)->assertSuccessful()->assertActionVisible('create');
    }

    public function test_direct_create_and_dynamic_urls_cannot_start_another_submitted_application(): void
    {
        $this->entry('pending');
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->assertRedirect(CustomFormEntryResource::getUrl('index', ['tableFilters' => ['custom_form_id' => ['value' => $this->form->id]]]));
        Livewire::withQueryParams([])->test(StudentDynamicFormPage::class, ['slug' => $this->form->slug])
            ->assertRedirect(CustomFormEntryResource::getUrl('index', ['custom_form_id' => $this->form->id]));
        $this->assertSame(1, $this->entryQuery()->count());
    }

    public function test_existing_draft_can_be_resumed_saved_and_submitted_without_creating_another_row(): void
    {
        $entry = $this->entry('draft');
        $component = Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->assertNoRedirect()->assertSet('draftEntryId', $entry->id)->set('data.data.full_name', 'Updated draft')
            ->callAction('save_draft')->assertHasNoActionErrors();
        $this->assertSame(1, $this->entryQuery()->count());
        $this->assertSame('Updated draft', $entry->fresh()->data['full_name']);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->set('data.data.full_name', 'Submitted draft')->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'))->assertHasNoFormErrors();
        $this->assertSame(1, $this->entryQuery()->count());
        $this->assertSame('pending', $entry->fresh()->review_status);
        $this->assertSame('Submitted draft', $entry->fresh()->data['full_name']);
    }

    public function test_a_stale_create_page_cannot_insert_a_second_entry(): void
    {
        $first = Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->set('data.data.full_name', 'First application');
        $stale = Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->set('data.data.full_name', 'Duplicate application');
        $first->call('create')->assertHasNoFormErrors();
        $original = $this->entryQuery()->sole()->getRawOriginal();
        $stale->call('create')->assertHasErrors(['custom_form_id']);
        $this->assertSame(1, $this->entryQuery()->count());
        $this->assertSame($original, $this->entryQuery()->sole()->getRawOriginal());
    }

    public function test_a_stale_draft_action_cannot_create_a_second_entry(): void
    {
        $component = Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)
            ->set('data.data.full_name', 'Duplicate draft');
        $entry = $this->entry('draft');
        $before = $entry->fresh()->getRawOriginal();
        $component->callAction('save_draft')->assertHasErrors(['custom_form_id']);
        $this->assertSame(1, $this->entryQuery()->count());
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
    }

    public function test_a_stale_dynamic_form_cannot_insert_a_second_entry(): void
    {
        $component = Livewire::withQueryParams([])->test(StudentDynamicFormPage::class, ['slug' => $this->form->slug])
            ->set('data.full_name', 'Duplicate dynamic submission');
        $this->entry('pending');
        $component->call('save')->assertHasErrors(['custom_form_id']);
        $this->assertSame(1, $this->entryQuery()->count());
    }

    public function test_staff_can_still_create_multiple_entries(): void
    {
        $this->candidate->forceFill(['registration_type' => 'admin'])->save();
        foreach ([1, 2] as $number) {
            CandidateFormEntryLimit::create($this->form->id, fn () => $this->entry('pending'));
        }
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)->assertSuccessful()->assertActionVisible('create');
        $this->assertSame(2, $this->entryQuery()->count());
    }

    public function test_a_returned_application_is_corrected_and_resubmitted_using_the_same_entry(): void
    {
        $entry = $this->entry('rejected');
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->set('data.data.full_name', 'Corrected application')->call('save')->assertHasNoFormErrors();
        $this->assertSame(1, $this->entryQuery()->count());
        $this->assertSame('Corrected application', $entry->fresh()->data['full_name']);
        $this->assertSame('pending', $entry->fresh()->review_status);
    }

    private function entry(string $status): CustomFormEntry
    {
        return CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $this->form->id, 'created_by' => $this->candidate->id,
            'review_status' => $status, 'data' => ['registration_status' => $status, 'full_name' => 'Existing application'],
        ]);
    }

    private function entryQuery()
    {
        return CustomFormEntry::query()->where('custom_form_id', $this->form->id)->where('created_by', $this->candidate->id);
    }

    private function form(string $slug): CustomForm
    {
        $form = CustomForm::query()->create([
            'name' => $slug, 'slug' => $slug, 'is_active' => true,
            'allowed_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $form->fields()->create(['name' => 'full_name', 'label' => 'Name', 'type' => 'text_input', 'required' => true]);
        ClosingDate::query()->create([
            'name' => $slug, 'type' => ClosingDate::customFormTypeKey($form->id), 'status' => 'open',
            'start_date' => today()->subWeek(), 'end_date' => today()->addWeek(),
        ]);

        return $form;
    }
}
