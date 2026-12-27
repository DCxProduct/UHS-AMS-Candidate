<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Pages\ListCandidateSubmitPopupSettings;
use App\Models\CandidateSubmitPopupSetting;
use App\Models\User;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CandidateSubmitPopupBulkEditTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $this->editor = User::query()->forceCreate([
            'name' => 'Popup editor', 'username' => 'popup-bulk-editor', 'registration_type' => 'admin',
            'password' => 'password', 'is_active' => true, 'date_of_birth' => '1990-01-01',
        ]);
        foreach (['ViewAny', 'Update'] as $action) {
            $this->editor->givePermissionTo(Permission::findOrCreate($action.':CandidateSubmitPopupSetting', 'web'));
        }
        $this->actingAs($this->editor);
        CandidateSubmitPopupSetting::singleton();
    }

    public static function localesAndActiveStates(): array
    {
        return ['English inactive' => ['en', false], 'Khmer active' => ['km', true]];
    }

    #[DataProvider('localesAndActiveStates')]
    public function test_selected_forms_receive_the_same_content_and_status(string $locale, bool $active): void
    {
        app()->setLocale($locale);
        $first = $this->setting('first');
        $second = $this->setting('second');
        $unselected = $this->setting('unselected');
        $unselectedBefore = $unselected->fresh()->getRawOriginal();
        $fallbackBefore = CandidateSubmitPopupSetting::singleton()->getRawOriginal();
        $before = [$first->fresh()->getRawOriginal(), $second->fresh()->getRawOriginal()];
        $content = $this->content('Updated', $active);

        Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->callTableBulkAction('edit_popups', [$first, $second], data: $content)
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified(__('candidate_submit_popup_settings.updated_multiple', ['count' => 2]))
            ->assertDispatched('deselectAllTableRecords');

        foreach ([$first, $second] as $index => $setting) {
            $saved = $setting->fresh();
            $this->assertSame($content, $saved->only(array_keys($content)));
            $this->assertSame(Arr::except($before[$index], [...array_keys($content), 'updated_at']), Arr::except($saved->getRawOriginal(), [...array_keys($content), 'updated_at']));
            $this->assertSame('Updated', CandidateSubmitPopupSetting::forCustomFormId($saved->custom_form_id)->title_en);
        }
        $this->assertSame($unselectedBefore, $unselected->fresh()->getRawOriginal());
        $this->assertSame($fallbackBefore, CandidateSubmitPopupSetting::singleton()->getRawOriginal());
    }

    public function test_editor_loads_the_first_selected_forms_values_and_cancel_preserves_every_record(): void
    {
        $first = $this->setting('first', false);
        $second = $this->setting('second');
        $before = [$first->fresh()->getRawOriginal(), $second->fresh()->getRawOriginal()];
        Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->mountTableBulkAction('edit_popups', [$first, $second])
            ->assertTableBulkActionDataSet($first->only(array_keys($this->content('first', false))))
            ->setTableBulkActionData(['title_en' => 'Unsaved value'])
            ->unmountAction();
        $this->assertSame($before, [$first->fresh()->getRawOriginal(), $second->fresh()->getRawOriginal()]);
    }

    public function test_invalid_content_does_not_update_any_selected_form(): void
    {
        $first = $this->setting('first');
        $second = $this->setting('second');
        Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->callTableBulkAction('edit_popups', [$first, $second], data: ['title_en' => ''])
            ->assertHasTableBulkActionErrors(['title_en' => 'required']);
        $this->assertSame('first', $first->fresh()->title_en);
        $this->assertSame('second', $second->fresh()->title_en);
    }

    public function test_view_only_user_cannot_use_bulk_edit(): void
    {
        $setting = $this->setting('first');
        $this->editor->revokePermissionTo('Update:CandidateSubmitPopupSetting');
        Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->assertTableBulkActionHidden('edit_popups')
            ->mountTableBulkAction('edit_popups', [$setting]);
        $this->assertSame('first', $setting->fresh()->title_en);
    }

    public function test_removing_update_permission_after_opening_the_editor_prevents_saving(): void
    {
        $setting = $this->setting('first');
        $page = Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->mountTableBulkAction('edit_popups', [$setting])
            ->setTableBulkActionData($this->content('Not allowed'));
        $this->editor->revokePermissionTo('Update:CandidateSubmitPopupSetting');
        $page->callMountedTableBulkAction();
        $this->assertSame('first', $setting->fresh()->title_en);
    }

    public function test_selection_cannot_update_the_global_fallback_or_change_form_associations(): void
    {
        $first = $this->setting('first');
        $second = $this->setting('second');
        $fallback = CandidateSubmitPopupSetting::singleton();
        $before = $fallback->getRawOriginal();
        $formId = $first->custom_form_id;
        Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->callTableBulkAction('edit_popups', [$first, $fallback], data: [
                ...$this->content('Updated'), 'custom_form_id' => $second->custom_form_id,
                'custom_form_ids' => [$second->custom_form_id],
            ])->assertHasNoTableBulkActionErrors();
        $this->assertSame($formId, $first->fresh()->custom_form_id);
        $this->assertSame('Updated', $first->fresh()->title_en);
        $this->assertSame('second', $second->fresh()->title_en);
        $this->assertSame($before, $fallback->fresh()->getRawOriginal());
    }

    public function test_failure_during_bulk_save_rolls_back_all_selected_forms(): void
    {
        $first = $this->setting('first');
        $second = $this->setting('second');
        $page = Livewire::test(ListCandidateSubmitPopupSettings::class)
            ->mountTableBulkAction('edit_popups', [$first, $second])
            ->setTableBulkActionData($this->content('Updated'));
        CandidateSubmitPopupSetting::updating(function (CandidateSubmitPopupSetting $setting) use ($second): void {
            if ($setting->id === $second->id) {
                throw new RuntimeException('Simulated update failure');
            }
        });
        try {
            $page->callMountedTableBulkAction();
            $this->fail('Expected the second update to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated update failure', $exception->getMessage());
        }
        $this->assertSame('first', $first->fresh()->title_en);
        $this->assertSame('second', $second->fresh()->title_en);
    }

    private function setting(string $name, bool $active = true): CandidateSubmitPopupSetting
    {
        $form = CustomForm::query()->create(['name' => $name, 'slug' => $name, 'is_active' => true]);

        return CandidateSubmitPopupSetting::query()->create(['custom_form_id' => $form->id, ...$this->content($name, $active)]);
    }

    private function content(string $title, bool $active = true): array
    {
        return [
            'title_en' => $title, 'title_km' => 'សូមបញ្ជាក់ព័ត៌មាន',
            'description_en' => 'Review the application.', 'description_km' => 'សូមពិនិត្យព័ត៌មានរបស់អ្នក។',
            'confirm_label_en' => 'Confirm', 'confirm_label_km' => 'បញ្ជាក់',
            'cancel_label_en' => 'Cancel', 'cancel_label_km' => 'បោះបង់', 'is_active' => $active,
        ];
    }
}
