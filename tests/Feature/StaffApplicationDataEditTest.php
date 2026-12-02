<?php

namespace Tests\Feature;

use App\Models\CandidateSubmitPopupSetting;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use App\Models\WorkflowNotification;
use App\Support\StaffApplicationDataEditor;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\EditCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\ListCustomFormEntries;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StaffApplicationDataEditTest extends TestCase
{
    use RefreshDatabase;

    private SystemUser $staff;

    private User $candidate;

    private User $actor;

    private CustomForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::preventStrayRequests();
        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->staff = SystemUser::query()->create([
            'name' => 'Application editor', 'username' => 'application-editor', 'password' => 'password',
            'roles' => ['registrar_officer'], 'is_active' => true,
            'permissions' => ['ViewAny:CustomFormEntry', 'View:CustomFormEntry', 'Update:CustomFormEntry'],
        ]);
        $this->candidate = User::query()->forceCreate([
            'name' => 'Application owner', 'username' => 'application-owner', 'password' => 'password',
            'registration_type' => 'student', 'is_active' => true, 'date_of_birth' => '2000-01-01',
            'candidate_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $this->candidate->assignRole(Role::findOrCreate('candidate', 'web'));
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $action) {
            $this->candidate->givePermissionTo(Permission::findOrCreate($action.':CustomFormEntry', 'web'));
        }
        $this->form = CustomForm::query()->create([
            'name' => 'Candidate application', 'slug' => 'staff-edit-application', 'is_active' => true,
            'allowed_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $this->form->fields()->create(['name' => 'full_name', 'label' => 'Name', 'type' => 'text_input', 'required' => true]);
        $this->form->fields()->create(['name' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date_picker']);
        Role::findOrCreate('registrar_officer', 'web');
        $this->staff->syncLoginUser();
        $this->actor = $this->staff->findLinkedLoginUser();
        $this->actingAs($this->actor);
    }

    public static function statuses(): array
    {
        return array_map(fn (string $status): array => [$status], ['pending', 'approved', 'accepted', 'passed', 'rejected', 'failed']);
    }

    #[DataProvider('statuses')]
    public function test_authorized_staff_can_edit_application_answers_without_changing_workflow_or_payment(string $status): void
    {
        $entry = $this->application($status);
        $payment = DB::table('payments')->insertGetId([
            'users_id' => $this->candidate->id, 'form_id' => $this->form->id, 'custom_form_entry_id' => $entry->id,
            'status_payt' => 'paid', 'amount_kh' => 100000, 'datetime_pay' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = $entry->fresh()->getRawOriginal();
        $dataBefore = $entry->fresh()->data;
        $paymentBefore = (array) DB::table('payments')->find($payment);
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)
            ->assertSuccessful()->assertTableActionVisible('edit', $entry);
        $component = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->assertNoRedirect()->assertFormFieldIsEnabled('data.full_name')
            ->assertActionHidden('save_draft')
            ->assertActionVisible(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
            ->set('data.data.full_name', 'Corrected candidate name')
            ->set('data.data.date_of_birth', '2001-02-03 14:15:00')
            ->callAction(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
            ->assertHasNoFormErrors()->assertHasNoActionErrors()
            ->assertRedirect(CustomFormEntryResource::getUrl('index', ['tableFilters' => ['custom_form_id' => ['value' => $this->form->id]]]));

        $after = $entry->fresh();
        $this->assertSame('Corrected candidate name', $after->data['full_name']);
        $this->assertSame('2001-02-03', $after->data['date_of_birth']);
        $this->assertSame(Arr::except($before, ['data', 'updated_at']), Arr::except($after->getRawOriginal(), ['data', 'updated_at']));
        $this->assertSame(Arr::except($dataBefore, ['full_name', 'date_of_birth']), Arr::except($after->data, ['full_name', 'date_of_birth']));
        $this->assertSame($paymentBefore, (array) DB::table('payments')->find($payment));
        $this->assertSame(1, CustomFormEntry::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'updated', 'metadata->entry_id' => $entry->id, 'actor_type' => User::class, 'actor_id' => $this->actor->id]);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_view_only_staff_cannot_see_edit_or_use_the_direct_edit_route(): void
    {
        $entry = $this->application('pending');
        $this->staff->update(['permissions' => ['ViewAny:CustomFormEntry', 'View:CustomFormEntry']]);
        $this->staff->syncLoginUser();
        $this->actor->refresh()->unsetRelation('permissions')->unsetRelation('roles');
        Livewire::withQueryParams(['form_id' => $this->form->id])->test(ListCustomFormEntries::class)
            ->assertTableActionHidden('edit', $entry);
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])->assertForbidden();
    }

    public function test_staff_requires_application_list_access_as_well_as_update_permission(): void
    {
        $entry = $this->application('rejected');
        $this->staff->update(['permissions' => ['Update:CustomFormEntry']]);
        $this->staff->syncLoginUser();
        $this->actor->refresh()->unsetRelation('permissions')->unsetRelation('roles');
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])->assertForbidden();
    }

    public function test_staff_edits_preserve_workflow_changes_made_after_the_form_was_opened(): void
    {
        $entry = $this->application('pending');
        $component = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->set('data.data.full_name', 'Corrected during review');
        $current = $entry->fresh()->data;
        $current['registration_status'] = 'approved';
        $current['workflow_progress']['reviewed'] = true;
        DB::table('custom_form_entries')->where('id', $entry->id)->update([
            'review_status' => 'approved', 'data' => json_encode($current),
        ]);
        $before = $entry->fresh()->getRawOriginal();
        $component->call('save')->assertHasNoFormErrors();
        $after = $entry->fresh();
        $this->assertSame('Corrected during review', $after->data['full_name']);
        $this->assertSame(array_replace($current, ['full_name' => 'Corrected during review']), $after->data);
        $this->assertSame(Arr::except($before, ['data', 'updated_at']), Arr::except($after->getRawOriginal(), ['data', 'updated_at']));
    }

    public function test_staff_can_edit_a_locked_profile_without_resubmitting_it(): void
    {
        $this->form->update(['slug' => 'profile']);
        $section = $this->form->fields()->create(['name' => 'personal_details', 'label' => 'Personal details', 'type' => 'section']);
        $this->form->fields()->whereIn('name', ['full_name', 'date_of_birth'])->update(['parent_id' => $section->id]);
        $entry = $this->application('approved');
        $before = $entry->fresh()->getRawOriginal();
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->assertNoRedirect()->assertFormFieldIsEnabled('profile-wizard.data.full_name')
            ->set('data.data.full_name', 'Corrected profile name')->call('save')->assertHasNoFormErrors();
        $this->assertSame('Corrected profile name', $entry->fresh()->data['full_name']);
        $this->assertSame(Arr::except($before, ['data', 'updated_at']), Arr::except($entry->fresh()->getRawOriginal(), ['data', 'updated_at']));
    }

    public function test_a_loaded_page_cannot_save_after_update_permission_is_removed(): void
    {
        $entry = $this->application('pending');
        $before = $entry->fresh()->getRawOriginal();
        $component = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->set('data.data.full_name', 'Unauthorized change');
        $this->staff->update(['permissions' => ['ViewAny:CustomFormEntry', 'View:CustomFormEntry']]);
        $this->staff->syncLoginUser();
        $this->actor->refresh()->unsetRelation('permissions')->unsetRelation('roles');
        $component->call('save')->assertForbidden();
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
    }

    public function test_staff_cannot_forge_statuses_owners_or_other_non_form_data(): void
    {
        $entry = $this->application('approved');
        $before = $entry->fresh()->getRawOriginal();
        $dataBefore = $entry->fresh()->data;
        $this->form->fields()->create(['name' => 'registration_status', 'label' => 'Status', 'type' => 'text_input']);
        $this->form->fields()->create(['name' => 'workflow_progress', 'label' => 'Progress', 'type' => 'text_input']);
        $updated = StaffApplicationDataEditor::update($entry, [
            'full_name' => 'Allowed correction', 'registration_status' => 'draft', 'workflow_progress' => ['current_index' => 999],
            'candidate_id' => 'FORGED', 'created_by' => $this->staff->id, 'unconfigured_field' => 'Forged data',
        ]);
        $this->assertSame(Arr::except($before, ['data', 'updated_at']), Arr::except($updated->getRawOriginal(), ['data', 'updated_at']));
        $this->assertSame(array_replace($dataBefore, ['full_name' => 'Allowed correction']), $updated->data);
    }

    public function test_staff_uses_saved_candidate_values_without_prefilling_from_a_profile(): void
    {
        $profile = CustomForm::query()->create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]);
        CustomFormEntry::query()->forceCreate(['custom_form_id' => $profile->id, 'created_by' => $this->actor->id, 'data' => ['full_name' => 'Do not copy profile values']]);
        $entry = $this->application('pending');
        $entry->forceFill(['data' => array_replace($entry->data, ['full_name' => null])])->saveQuietly();
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertSet('data.data.full_name', null);
    }

    public function test_candidates_keep_their_submitted_application_locked(): void
    {
        $entry = $this->application('pending');
        $this->actingAs($this->candidate);
        $component = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertSuccessful()->assertFormFieldIsDisabled('data.full_name');
        $this->assertTrue($component->instance()->isLockedForEditing());
    }

    public function test_staff_save_opens_a_centered_confirmation_and_cancel_keeps_the_record_unchanged(): void
    {
        $entry = $this->application('approved');
        $before = $entry->fresh()->getRawOriginal();
        $save = TestAction::make('save')->schemaComponent('form-actions', schema: 'content');
        $component = Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->set('data.data.full_name', 'Unconfirmed correction')
            ->assertActionExists($save, function (Action $action): bool {
                $this->assertSame(Width::Medium, $action->getModalWidth());
                $this->assertSame(Alignment::Center, $action->getModalAlignment());
                $this->assertSame('heroicon-o-exclamation-triangle', $action->getModalIcon());
                $this->assertSame('danger', $action->getModalIconColor());
                $this->assertSame(['cancel', 'submit'], array_keys($action->getModalFooterActions()));
                $this->assertSame(__('app.confirm_save_application'), $action->getModalHeading());
                $this->assertSame(__('app.save_changes'), $action->getModalSubmitActionLabel());

                return true;
            })
            ->mountAction($save)->assertActionMounted($save);
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
        $component->unmountAction()->assertActionNotMounted($save)->assertNoRedirect();
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
    }

    public function test_candidate_confirmation_keeps_custom_text_with_the_centered_layout(): void
    {
        $entry = $this->application('rejected');
        CandidateSubmitPopupSetting::query()->create([
            'custom_form_id' => $this->form->id, 'is_active' => true,
            'title_en' => 'Check your answers', 'description_en' => 'Please review before submitting.',
            'confirm_label_en' => 'Confirm answers', 'cancel_label_en' => 'Keep editing',
        ]);
        $this->actingAs($this->candidate);
        $save = TestAction::make('save')->schemaComponent('form-actions', schema: 'content');
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertActionExists($save, function (Action $action): bool {
                $this->assertSame('Check your answers', $action->getModalHeading());
                $this->assertSame('Please review before submitting.', $action->getModalDescription());
                $this->assertSame('Confirm answers', $action->getModalSubmitActionLabel());
                $this->assertSame('Keep editing', $action->getModalCancelActionLabel());
                $this->assertSame(Alignment::Center, $action->getModalAlignment());
                $this->assertSame(['cancel', 'submit'], array_keys($action->getModalFooterActions()));

                return true;
            })->mountAction($save)->assertActionMounted($save)->unmountAction();
    }

    public function test_candidate_can_disable_the_confirmation_without_affecting_staff_save_confirmation(): void
    {
        $entry = $this->application('rejected');
        CandidateSubmitPopupSetting::query()->create(['custom_form_id' => $this->form->id, 'is_active' => false]);
        $save = TestAction::make('save')->schemaComponent('form-actions', schema: 'content');
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertActionExists($save, fn (Action $action): bool => $action->shouldOpenModal());
        $this->actingAs($this->candidate);
        Livewire::withQueryParams([])->test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->assertActionExists($save, fn (Action $action): bool => ! $action->shouldOpenModal());
    }

    private function application(string $status): CustomFormEntry
    {
        $workflow = WorkflowNotification::query()->create(['name' => 'Frozen application workflow', 'stages' => [
            ['type' => 'stage', 'data' => ['stage_type' => 'form_submission']],
            ['type' => 'stage', 'data' => ['stage_type' => 'review', 'responsible_role' => ['registrar_officer']]],
            ['type' => 'stage', 'data' => ['stage_type' => 'payment', 'responsible_role' => ['cashier_officer']]],
        ]]);
        $workflow->forms()->attach($this->form->id);
        $entry = CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $this->form->id, 'created_by' => $this->candidate->id, 'review_status' => $status,
            'data' => ['full_name' => 'Candidate original name', 'date_of_birth' => '2000-01-01',
                'registration_status' => $status, 'candidate_status' => 'pending', 'submitted_at' => '2026-12-01 10:00:00'],
        ]);
        $entry->forceFill(['candidate_id' => 'CAND-007', 'reviewed_by' => $this->staff->id, 'reviewed_at' => now()])->saveQuietly();
        Mail::fake();
        Notification::fake();

        return $entry->fresh();
    }
}
