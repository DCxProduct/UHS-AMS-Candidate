<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\CandidateSubmitPopupSettingResource;
use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Pages\CreateCandidateSubmitPopupSetting;
use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Pages\EditCandidateSubmitPopupSetting;
use App\Models\CandidateSubmitPopupSetting;
use App\Models\Role;
use App\Models\User;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CandidateSubmitPopupBulkCreateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $admin = User::query()->forceCreate([
            'name' => 'Popup administrator', 'username' => 'popup-bulk-admin', 'registration_type' => 'admin',
            'password' => 'password', 'is_active' => true, 'date_of_birth' => '1990-01-01',
        ]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    public function test_create_saves_the_same_content_for_multiple_forms_and_leaves_other_forms_unchanged(): void
    {
        $forms = [$this->form('bachelor'), $this->form('master'), $this->form('doctor')];
        $unselected = $this->form('unselected');
        $existingForm = $this->form('existing');
        $existing = CandidateSubmitPopupSetting::query()->create(['custom_form_id' => $existingForm->id, ...$this->content()]);
        CandidateSubmitPopupSetting::singleton();
        $before = $existing->fresh()->getRawOriginal();

        Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->assertFormFieldExists('custom_form_ids', function (Select $field) use ($forms, $existingForm): bool {
                $this->assertTrue($field->isMultiple());
                $this->assertArrayHasKey($forms[0]->id, $field->getOptions());
                $this->assertArrayNotHasKey($existingForm->id, $field->getOptions());

                return true;
            })
            ->fillForm(['custom_form_ids' => array_map(fn ($form) => $form->id, $forms), ...$this->content()])
            ->call('create')->assertHasNoFormErrors()
            ->assertNotified(__('candidate_submit_popup_settings.created_multiple', ['count' => 3]))
            ->assertRedirect(CandidateSubmitPopupSettingResource::getUrl('index'));

        foreach ($forms as $form) {
            $setting = CandidateSubmitPopupSetting::query()->where('custom_form_id', $form->id)->sole();
            $this->assertSame($this->content(), $setting->only(array_keys($this->content())));
            $this->assertSame('Shared confirmation', CandidateSubmitPopupSetting::forCustomFormId($form->id)->localizedTitle());
        }
        $this->assertDatabaseMissing('candidate_submit_popup_settings', ['custom_form_id' => $unselected->id]);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
    }

    public function test_one_selected_form_and_create_another_still_work(): void
    {
        $first = $this->form('first');
        $second = $this->form('second');
        $page = Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->fillForm(['custom_form_ids' => [$first->id], ...$this->content()])
            ->call('create', true)->assertHasNoFormErrors()->assertNoRedirect()
            ->assertFormSet(['custom_form_ids' => []]);
        $page->fillForm(['custom_form_ids' => [$second->id], ...$this->content()])
            ->call('create')->assertHasNoFormErrors();
        foreach ([$first, $second] as $form) {
            $this->assertSame(1, CandidateSubmitPopupSetting::query()->where('custom_form_id', $form->id)->count());
        }
    }

    public function test_at_least_one_form_is_required(): void
    {
        Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->fillForm(['custom_form_ids' => [], ...$this->content()])
            ->call('create')->assertHasFormErrors(['custom_form_ids' => 'required']);
        $this->assertSame(0, CandidateSubmitPopupSetting::query()->whereNotNull('custom_form_id')->count());
    }

    public static function invalidSelections(): array
    {
        return ['already configured' => ['existing'], 'nonexistent' => ['missing'], 'deleted form' => ['deleted'], 'duplicate form' => ['duplicate']];
    }

    #[DataProvider('invalidSelections')]
    public function test_an_invalid_selection_does_not_create_any_settings(string $case): void
    {
        $valid = $this->form('valid');
        $invalid = $this->form('invalid');
        CandidateSubmitPopupSetting::singleton();
        $setting = null;
        if ($case === 'existing') {
            $setting = CandidateSubmitPopupSetting::query()->create(['custom_form_id' => $invalid->id, ...$this->content()]);
        } elseif ($case === 'deleted') {
            $invalid->delete();
        }
        $before = $setting?->fresh()->getRawOriginal();
        $invalidId = match ($case) {
            'missing' => 999999,
            'duplicate' => $valid->id,
            default => $invalid->id,
        };
        Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->fillForm(['custom_form_ids' => [$valid->id, $invalidId], ...$this->content()])
            ->call('create')->assertHasFormErrors();
        $this->assertDatabaseMissing('candidate_submit_popup_settings', ['custom_form_id' => $valid->id]);
        $this->assertSame($before, $setting?->fresh()->getRawOriginal());
    }

    public function test_a_failure_in_the_second_record_rolls_back_the_entire_batch(): void
    {
        $first = $this->form('first');
        $second = $this->form('second');
        $page = Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->fillForm(['custom_form_ids' => [$first->id, $second->id], ...$this->content()]);
        CandidateSubmitPopupSetting::creating(function (CandidateSubmitPopupSetting $setting) use ($second): void {
            if ((int) $setting->custom_form_id === $second->id) {
                throw new RuntimeException('Simulated second record failure');
            }
        });
        try {
            $page->call('create');
            $this->fail('Expected the second record to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated second record failure', $exception->getMessage());
        }
        $this->assertSame(0, CandidateSubmitPopupSetting::query()->whereNotNull('custom_form_id')->count());
    }

    public function test_bulk_created_settings_can_be_edited_independently(): void
    {
        $first = $this->form('first');
        $second = $this->form('second');
        Livewire::test(CreateCandidateSubmitPopupSetting::class)
            ->fillForm(['custom_form_ids' => [$first->id, $second->id], ...$this->content()])
            ->call('create')->assertHasNoFormErrors();
        $setting = CandidateSubmitPopupSetting::query()->where('custom_form_id', $first->id)->sole();
        Livewire::test(EditCandidateSubmitPopupSetting::class, ['record' => $setting->id])
            ->assertFormFieldIsHidden('custom_form_ids')
            ->fillForm(['title_en' => 'First form only'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($first->id, $setting->fresh()->custom_form_id);
        $this->assertSame('First form only', CandidateSubmitPopupSetting::forCustomFormId($first->id)->title_en);
        $this->assertSame('Shared confirmation', CandidateSubmitPopupSetting::forCustomFormId($second->id)->title_en);
    }

    private function form(string $slug): CustomForm
    {
        return CustomForm::query()->create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
    }

    private function content(): array
    {
        return [
            'title_en' => 'Shared confirmation', 'title_km' => 'សូមបញ្ជាក់ព័ត៌មាន',
            'description_en' => 'Review your application.', 'description_km' => 'សូមពិនិត្យព័ត៌មានរបស់អ្នក។',
            'confirm_label_en' => 'Confirm', 'confirm_label_km' => 'បញ្ជាក់',
            'cancel_label_en' => 'Cancel', 'cancel_label_km' => 'បោះបង់', 'is_active' => false,
        ];
    }
}
