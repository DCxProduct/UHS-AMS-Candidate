<?php

namespace Tests\Feature;

use App\Filament\Pages\StudentDynamicFormPage;
use App\Models\Role;
use App\Models\User;
use App\Support\CustomFormEntryFiles;
use App\Support\CustomFormUploads;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\CreateCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\EditCustomFormEntry;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CustomFormUploadIsolationTest extends TestCase
{
    use RefreshDatabase;

    private CustomForm $profile;

    private CustomForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Storage::fake('private');
        Storage::fake('public');
        Http::fake();
        Mail::fake();
        $this->profile = CustomForm::query()->create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]);
        $this->form = CustomForm::query()->create([
            'name' => 'Upload application', 'slug' => 'upload-application', 'is_active' => true,
            'allowed_roles' => ['national_entrance_exam_application_bachelor'],
        ]);
        $this->form->fields()->create(['name' => 'document', 'type' => 'file_upload', 'sort' => 1]);
        $this->form->fields()->create(['name' => 'photo', 'type' => 'image_upload', 'sort' => 2]);
    }

    public function test_same_upload_names_are_stored_separately_and_each_entry_downloads_its_own_contents(): void
    {
        $entries = [];
        foreach (['one', 'two'] as $name) {
            $candidate = $this->candidate($name);
            $this->page()
                ->set('data.data.document', [UploadedFile::fake()->createWithContent('same.pdf', '%PDF-1.4 '.$name)])
                ->set('data.data.photo', [UploadedFile::fake()->image('same.png')])
                ->call('create')->assertHasNoFormErrors();
            $entry = CustomFormEntry::query()->where('custom_form_id', $this->form->id)->where('created_by', $candidate->id)->sole();
            $entries[] = $entry;
            foreach (['document', 'photo'] as $fieldName) {
                $field = $this->form->fields()->where('name', $fieldName)->sole();
                $path = $entry->data[$fieldName];
                $this->assertStringStartsWith(CustomFormUploads::directory($this->form->id, $field->id, $entry).'/', $path);
                Storage::disk('private')->assertExists($path);
            }
            $this->assertCount(2, app(CustomFormEntryFiles::class)->files($entry));
            $response = $this->get(route('protected.custom-form-entry-document', ['entry' => $entry, 'fileIndex' => 0]));
            $response->assertOk();
            $this->assertSame('%PDF-1.4 '.$name, $response->streamedContent());
        }
        $this->assertNotSame($entries[0]->data['document'], $entries[1]->data['document']);
        $this->assertNotSame($entries[0]->data['photo'], $entries[1]->data['photo']);
        $this->get(route('protected.custom-form-entry-document', ['entry' => $entries[0], 'fileIndex' => 0]))->assertForbidden();
    }

    public function test_foreign_paths_cannot_be_submitted_or_saved_as_a_draft_even_when_the_file_exists(): void
    {
        $owner = $this->candidate('owner');
        $field = $this->form->fields()->where('name', 'document')->sole();
        $path = CustomFormUploads::directory($this->form->id, $field->id).'/private.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 owner-only');
        $owned = CustomFormEntry::query()->create(['custom_form_id' => $this->form->id, 'created_by' => $owner->id, 'data' => ['document' => $path]]);
        $candidate = $this->candidate('other');

        foreach (['create', 'save_draft'] as $action) {
            $page = $this->page()->set('data.data.document', [$path]);
            if ($action === 'create') {
                $page->call('create');
            } else {
                $page->callAction('save_draft');
            }
            $page->assertHasFormErrors();
            $this->assertDatabaseMissing('custom_form_entries', ['custom_form_id' => $this->form->id, 'created_by' => $candidate->id]);
        }
        $this->assertSame($path, $owned->fresh()->data['document']);
        $this->assertSame('%PDF-1.4 owner-only', Storage::disk('private')->get($path));
    }

    public function test_a_foreign_scoped_path_is_not_counted_or_served_even_if_copied_into_another_entry(): void
    {
        $this->candidate('original');
        $field = $this->form->fields()->where('name', 'photo')->sole();
        $path = CustomFormUploads::directory($this->form->id, $field->id).'/private.png';
        Storage::disk('private')->put($path, 'private-image');
        $candidate = $this->candidate('copied');
        $entry = CustomFormEntry::query()->create(['custom_form_id' => $this->form->id, 'created_by' => $candidate->id, 'data' => ['photo' => $path]]);
        $this->assertSame([], app(CustomFormEntryFiles::class)->files($entry));
        $this->get(route('protected.custom-form-entry-document', ['entry' => $entry, 'fileIndex' => 0]))->assertNotFound();
    }

    public function test_owned_legacy_profile_uploads_are_retained_but_other_candidates_cannot_reuse_them(): void
    {
        $candidate = $this->candidate('legacy');
        $this->profile->fields()->create(['name' => 'photo', 'type' => 'image_upload']);
        $path = 'custom-form-uploads/legacy-photo.png';
        Storage::disk('private')->put($path, 'legacy-image');
        $profile = CustomFormEntry::query()->where('custom_form_id', $this->profile->id)->where('created_by', $candidate->id)->sole();
        $profile->update(['data' => ['registration_status' => 'pending', 'photo' => $path]]);
        $field = $this->form->fields()->where('name', 'photo')->sole();
        $this->assertTrue(CustomFormUploads::canUsePath($path, $this->form->id, $field->id));
        $this->page()->call('create')->assertHasNoFormErrors();
        $entry = CustomFormEntry::query()->where('custom_form_id', $this->form->id)->where('created_by', $candidate->id)->sole();
        $this->assertSame($path, $entry->data['photo']);

        $this->candidate('not-legacy-owner');
        $this->assertFalse(CustomFormUploads::canUsePath($path, $this->form->id, $field->id));
    }

    public function test_dynamic_form_page_uses_the_same_candidate_scoped_storage(): void
    {
        $candidate = $this->candidate('dynamic');
        Livewire::test(StudentDynamicFormPage::class, ['slug' => $this->form->slug])
            ->set('data.document', [UploadedFile::fake()->createWithContent('same.pdf', '%PDF-1.4 dynamic')])
            ->call('save')->assertHasNoFormErrors();
        $entry = CustomFormEntry::query()->where('custom_form_id', $this->form->id)->where('created_by', $candidate->id)->sole();
        $field = $this->form->fields()->where('name', 'document')->sole();
        $this->assertStringStartsWith(CustomFormUploads::directory($this->form->id, $field->id, $entry).'/', $entry->data['document']);
        $this->assertSame('%PDF-1.4 dynamic', Storage::disk('private')->get($entry->data['document']));
    }

    public function test_staff_replacement_upload_is_stored_under_the_application_owner_without_changing_status(): void
    {
        $candidate = $this->candidate('staff-target');
        $entry = CustomFormEntry::query()->create(['custom_form_id' => $this->form->id, 'created_by' => $candidate->id, 'review_status' => 'approved', 'data' => ['registration_status' => 'approved']]);
        DB::table('custom_form_entries')->where('id', $entry->id)->update(['review_status' => 'approved', 'data' => json_encode(['registration_status' => 'approved'])]);
        $entry->refresh();
        $staff = User::query()->create(['name' => 'Upload staff', 'username' => 'upload-staff', 'registration_type' => 'admin', 'password' => 'password', 'is_active' => true, 'date_of_birth' => '1990-01-01']);
        $staff->assignRole(Role::findOrCreate('admin', 'web'));
        foreach (['ViewAny', 'View', 'Update'] as $permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission.':CustomFormEntry', 'web'));
        }
        $this->actingAs($staff);
        Livewire::test(EditCustomFormEntry::class, ['record' => $entry->id])
            ->set('data.data.document', [UploadedFile::fake()->createWithContent('same.pdf', '%PDF-1.4 staff correction')])
            ->call('save')->assertHasNoFormErrors();
        $entry->refresh();
        $field = $this->form->fields()->where('name', 'document')->sole();
        $this->assertStringStartsWith(CustomFormUploads::directory($this->form->id, $field->id, $entry).'/', $entry->data['document']);
        $this->assertSame($candidate->id, $entry->created_by);
        $this->assertSame('approved', $entry->review_status);
        $this->assertSame('approved', $entry->data['registration_status']);
    }

    private function candidate(string $name): User
    {
        $user = User::query()->create(['name' => $name, 'username' => 'upload-'.$name, 'registration_type' => 'student', 'is_active' => true, 'date_of_birth' => '2000-01-01', 'password' => 'password']);
        $role = Role::findOrCreate('candidate', 'web');
        foreach (['ViewAny', 'View', 'Create', 'Update'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission.':CustomFormEntry', 'web'));
        }
        $user->assignRole($role, Role::findOrCreate('national_entrance_exam_application_bachelor', 'web'));
        CustomFormEntry::query()->create(['custom_form_id' => $this->profile->id, 'created_by' => $user->id, 'review_status' => 'pending', 'data' => ['registration_status' => 'pending']]);
        $this->actingAs($user);

        return $user;
    }

    private function page()
    {
        return Livewire::withQueryParams(['form_id' => $this->form->id])->test(CreateCustomFormEntry::class)->assertSuccessful();
    }
}
