<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ClosingDates\Pages\CreateClosingDate;
use App\Filament\Admin\Resources\ClosingDates\Pages\EditClosingDate;
use App\Models\ClosingDate;
use App\Models\DegreeLevel;
use App\Models\Major;
use App\Models\Role;
use App\Models\User;
use App\Support\ClosingDateWorkflow;
use Carbon\Carbon;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

class ClosingDateScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new ReflectionProperty(CustomForm::class, 'profileFormIdCache'))->setValue(null, []);
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $admin = User::query()->forceCreate([
            'registration_type' => 'admin', 'name' => 'Schedule administrator', 'username' => 'schedule_admin',
            'email' => 'schedule_admin@example.test', 'date_of_birth' => '2000-01-01', 'password' => 'password', 'is_active' => true,
        ]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    public function test_the_same_form_can_be_selected_and_created_again_without_replacing_its_previous_schedule(): void
    {
        $degree = DegreeLevel::query()->create(['key' => 'bachelor', 'label_en' => 'Bachelor', 'is_active' => true]);
        $form = $this->form('Repeatable application');
        $profile = $this->form('Profile', 'profile');
        $inactive = $this->form('Inactive application');
        $inactive->update(['is_active' => false]);
        $type = ClosingDate::customFormTypeKey($form->id);
        $create = Livewire::test(CreateClosingDate::class)->fillForm([
            'name' => 'First intake', 'type' => [$type], 'status' => 'open',
            'start_date' => '2026-11-01', 'end_date' => '2026-11-10',
        ])->call('create')->assertHasFormErrors(['degree_level_id' => 'required']);
        $this->assertDatabaseCount('closing_dates', 0);
        $create->fillForm(['degree_level_id' => $degree->id])->call('create')->assertHasNoFormErrors();
        $original = ClosingDate::query()->sole();

        $options = ClosingDate::selectableTypeOptions();
        $this->assertArrayHasKey($type, $options);
        $this->assertArrayNotHasKey(ClosingDate::customFormTypeKey($profile->id), $options);
        $this->assertArrayNotHasKey(ClosingDate::customFormTypeKey($inactive->id), $options);
        Livewire::test(CreateClosingDate::class)->fillForm([
            'name' => 'Second intake', 'type' => [$type], 'status' => 'open',
            'degree_level_id' => $degree->id,
            'start_date' => '2026-11-05', 'end_date' => '2026-11-20',
        ])->call('create')->assertHasNoFormErrors();

        $this->assertSame(2, ClosingDate::query()->where('type', $type)->count());
        $this->assertSame('First intake', $original->fresh()->name);
        $this->assertSame('2026-11-10', $original->fresh()->end_date->toDateString());
        $this->assertSame('2026-11-20', ClosingDate::query()->latest('id')->first()->end_date->toDateString());
    }

    public function test_editing_can_reuse_a_form_already_selected_by_another_schedule(): void
    {
        $degree = DegreeLevel::query()->create(['key' => 'bachelor', 'label_en' => 'Bachelor', 'is_active' => true]);
        $firstForm = $this->form('First application');
        $secondForm = $this->form('Second application');
        $first = $this->schedule($firstForm, '2026-11-01', '2026-11-10');
        $second = $this->schedule($secondForm, '2026-11-01', '2026-11-20');
        $type = ClosingDate::customFormTypeKey($firstForm->id);

        $edit = Livewire::test(EditClosingDate::class, ['record' => $second->getRouteKey()])
            ->set('data.type', $type)->call('save')->assertHasFormErrors(['degree_level_id' => 'required']);
        $this->assertSame(ClosingDate::customFormTypeKey($secondForm->id), $second->fresh()->type);
        $edit->fillForm(['degree_level_id' => $degree->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($type, $first->fresh()->type);
        $this->assertSame($type, $second->fresh()->type);
        $this->assertSame($degree->id, $second->fresh()->degree_level_id);
        $this->assertSame(2, ClosingDate::query()->where('type', $type)->count());
    }

    public function test_existing_profile_and_inactive_form_selections_show_localized_names_when_editing(): void
    {
        $profile = $this->form('Profile', 'profile');
        $profile->update(['name' => json_encode(['en' => 'Profile', 'km' => 'ប្រវត្តិរូប'], JSON_UNESCAPED_UNICODE)]);
        $inactive = $this->form('Archived application');
        $inactive->update(['is_active' => false]);
        $profileSchedule = $this->schedule($profile, '2026-11-01', '2026-11-10');
        $inactiveSchedule = $this->schedule($inactive, '2026-11-01', '2026-11-10');
        $inactiveSchedule->update(['type' => 'custom_form_'.$inactive->id]);
        app()->setLocale('km');

        foreach ([[$profileSchedule, 'ប្រវត្តិរូប'], [$inactiveSchedule, 'Archived application']] as [$schedule, $expectedLabel]) {
            $this->assertArrayNotHasKey($schedule->type, ClosingDate::selectableTypeOptions());
            $component = Livewire::test(EditClosingDate::class, ['record' => $schedule->id])->assertSuccessful();
            $field = $component->instance()->form->getFlatFields(withHidden: true)['type'];
            $this->assertSame($expectedLabel, $field->getOptionLabel());
            $this->assertSame($schedule->type, $component->get('data.type'));
        }
        $this->assertTrue(ClosingDateWorkflow::checkByCustomFormId($profile->id)['can_submit']);
    }

    public static function dateRangeEditingOrders(): array
    {
        return [
            'later start first' => ['2026-10-20', '2026-10-31', 'start_date', '2026-11-11', '2026-11-30'],
            'earlier end first' => ['2026-11-20', '2026-11-30', 'end_date', '2026-11-10', '2026-11-01'],
        ];
    }

    #[DataProvider('dateRangeEditingOrders')]
    public function test_either_date_can_be_edited_first_without_changing_the_other_date_or_saving_an_invalid_range(
        string $originalStart,
        string $originalEnd,
        string $firstField,
        string $firstValue,
        string $otherValue,
    ): void {
        $degree = DegreeLevel::query()->create(['key' => 'editing-range', 'label_en' => 'Editing range degree', 'is_active' => true]);
        $schedule = $this->schedule($this->form('Editable date range'), $originalStart, $originalEnd);
        $schedule->update(['degree_level_id' => $degree->id]);
        $before = $schedule->fresh()->getRawOriginal();
        $otherField = $firstField === 'start_date' ? 'end_date' : 'start_date';
        $edit = Livewire::test(EditClosingDate::class, ['record' => $schedule->getRouteKey()]);
        $originalOther = $edit->get('data.'.$otherField);
        $fields = $edit->instance()->form->getFlatFields(withHidden: true);
        $this->assertNull($fields['start_date']->getMaxDate());
        $this->assertNull($fields['end_date']->getMinDate());

        $edit->set('data.'.$firstField, $firstValue)
            ->assertSet('data.'.$firstField, $firstValue)
            ->assertSet('data.'.$otherField, $originalOther);
        $this->assertSame($before, $schedule->fresh()->getRawOriginal());
        $edit->call('save')->assertHasFormErrors(['start_date', 'end_date']);
        $this->assertSame($before, $schedule->fresh()->getRawOriginal());

        $edit->set('data.'.$otherField, $otherValue)->call('save')->assertHasNoFormErrors();
        $saved = $schedule->fresh();
        $this->assertSame($firstValue, $saved->{$firstField}->toDateString());
        $this->assertSame($otherValue, $saved->{$otherField}->toDateString());
        $this->assertSame($degree->id, $saved->degree_level_id);
        $this->assertDatabaseCount('closing_dates', 1);
    }

    public function test_creating_an_open_schedule_without_an_end_date_keeps_it_open_until_manually_closed(): void
    {
        $degree = DegreeLevel::query()->create(['key' => 'no-end', 'label_en' => 'No end date degree', 'is_active' => true]);
        $form = $this->form('Ongoing schedule');
        $type = ClosingDate::customFormTypeKey($form->id);
        $create = Livewire::test(CreateClosingDate::class)->fillForm([
            'name' => 'Ongoing intake', 'type' => [$type],
            'degree_level_id' => $degree->id, 'status' => 'open', 'start_date' => null, 'end_date' => null,
        ])->call('create')->assertHasFormErrors(['start_date' => 'required']);
        $this->assertDatabaseCount('closing_dates', 0);

        $create->fillForm(['start_date' => today()->toDateString()])->call('create')->assertHasNoFormErrors();
        $schedule = ClosingDate::query()->sole();
        $this->assertSame('2026-11-01', $schedule->start_date->toDateString());
        $this->assertNull($schedule->end_date);
        $this->assertOpen($form, null);
        $this->assertTrue(ClosingDate::isApplicationOpen($type));
        $this->travelTo(Carbon::parse('2040-12-31 23:59:59'));
        $this->assertOpen($form, null);
        $this->assertTrue(ClosingDate::isApplicationOpen($type));
        $this->assertSame('open', $schedule->fresh()->status);

        $schedule->update(['status' => 'closed']);
        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertFalse(ClosingDate::isApplicationOpen($type));
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
        $this->assertTrue(ClosingDate::shouldShowContact($form->id));
    }

    public function test_a_future_schedule_without_an_end_date_waits_until_its_start_date(): void
    {
        $form = $this->form('Future ongoing schedule');
        $schedule = $this->schedule($form, '2026-11-05', null);
        $this->assertSame(ClosingDateWorkflow::STATE_HIDDEN, ClosingDateWorkflow::checkByCustomFormId($form->id)['state']);
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertFalse(ClosingDate::isApplicationOpen($schedule->type));

        $this->travelTo(Carbon::parse('2026-11-05 00:00:00'));
        $this->assertOpen($form, null);
        $this->assertTrue(ClosingDate::isApplicationOpen($schedule->type));

        $schedule->update(['status' => 'not_open']);
        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertFalse(ClosingDate::isApplicationOpen($schedule->type));
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
    }

    public function test_an_end_date_can_be_cleared_and_added_again_in_the_edit_form(): void
    {
        $degree = DegreeLevel::query()->create(['key' => 'edit-end', 'label_en' => 'Edit end date degree', 'is_active' => true]);
        $form = $this->form('Editable ongoing schedule');
        $schedule = $this->schedule($form, '2026-11-01', '2026-11-10');
        $schedule->update(['degree_level_id' => $degree->id]);
        Livewire::test(EditClosingDate::class, ['record' => $schedule->id])
            ->fillForm(['end_date' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($schedule->fresh()->end_date);
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00'));
        $this->assertOpen($form, null);

        Livewire::test(EditClosingDate::class, ['record' => $schedule->id])
            ->fillForm(['end_date' => '2026-11-21'])->call('save')->assertHasNoFormErrors();
        $this->assertOpen($form, '21 Nov 2026');
        $this->travelTo(Carbon::parse('2026-11-22 00:00:00'));
        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
    }

    public function test_an_ongoing_open_schedule_takes_priority_over_a_dated_schedule_for_the_same_form(): void
    {
        $form = $this->form('Overlapping ongoing schedule');
        $ongoing = $this->schedule($form, '2026-11-01', null);
        $dated = $this->schedule($form, '2026-11-01', '2026-11-30');
        $this->assertSame($ongoing->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, null);

        $ongoing->update(['status' => 'closed']);
        $this->assertSame($dated->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, '30 Nov 2026');
    }

    public function test_an_expired_schedule_can_be_followed_by_a_new_open_schedule_for_the_same_form(): void
    {
        $form = $this->form('Renewed application');
        $expired = $this->schedule($form, '2026-10-01', '2026-10-31');
        $this->assertSame('closed', $expired->fresh()->status);
        $active = $this->schedule($form, '2026-11-01', '2026-11-30');

        $this->assertSame($active->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, '30 Nov 2026');
        $this->assertSame('closed', $expired->fresh()->status);
        $this->assertSame(2, ClosingDate::query()->count());
    }

    public function test_overlapping_open_schedules_use_the_furthest_end_date_even_when_a_shorter_schedule_was_inserted_later(): void
    {
        $form = $this->form('Overlapping application');
        $long = $this->schedule($form, '2026-10-20', '2026-11-30');
        $short = $this->schedule($form, '2026-11-01', '2026-11-05');
        $this->assertGreaterThan($long->id, $short->id);

        $this->assertSame($long->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, '30 Nov 2026');
        $this->assertSame('30 Nov 2026', ClosingDateWorkflow::check(ClosingDate::customFormTypeKey($form->id))['end_date']);
    }

    public static function competingNonCurrentSchedules(): array
    {
        return [
            'future extends the period' => ['open', '2026-12-01', '2026-12-31', true, '31 Dec 2026'],
            'manually closed' => ['closed', '2026-10-01', '2026-12-31', false, '15 Nov 2026'],
            'not open' => ['not_open', '2026-10-01', '2026-12-31', false, '15 Nov 2026'],
            'expired' => ['open', '2026-10-01', '2026-10-31', false, '15 Nov 2026'],
        ];
    }

    #[DataProvider('competingNonCurrentSchedules')]
    public function test_enabled_schedules_extend_the_period_while_disabled_records_do_not(string $status, string $start, string $end, bool $usesOther, string $expectedEnd): void
    {
        $form = $this->form('Active application');
        $active = $this->schedule($form, '2026-11-01', '2026-11-15');
        $other = $this->schedule($form, $start, $end, $status);

        $this->assertSame(($usesOther ? $other : $active)->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, $expectedEnd);
    }

    public function test_an_open_schedule_includes_its_entire_start_and_end_dates_then_closes_after_midnight(): void
    {
        $form = $this->form('One day application');
        $this->schedule($form, '2026-11-01', '2026-11-01');
        $this->travelTo(Carbon::parse('2026-11-01 00:00:00'));
        $this->assertOpen($form, '01 Nov 2026');
        $this->travelTo(Carbon::parse('2026-11-01 23:59:59'));
        $this->assertOpen($form, '01 Nov 2026');
        $this->travelTo(Carbon::parse('2026-11-02 00:00:00'));

        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertTrue(ClosingDate::isCustomFormClosed($form->id));
        $this->assertSame(ClosingDateWorkflow::STATE_EXPIRED, ClosingDateWorkflow::checkByCustomFormId($form->id)['state']);
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
    }

    public function test_an_explicitly_closed_old_record_does_not_bring_a_future_start_date_forward(): void
    {
        $form = $this->form('Gapped application');
        $this->schedule($form, '2026-10-01', '2026-10-31');
        $future = $this->schedule($form, '2026-11-05', '2026-11-20');
        $state = ClosingDateWorkflow::checkByCustomFormId($form->id);

        $this->assertSame($future->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertSame(ClosingDateWorkflow::STATE_HIDDEN, $state['state']);
        $this->assertFalse($state['can_see_form']);
        $this->assertFalse($state['can_open_form']);
        $this->assertFalse($state['can_submit']);
        $this->travelTo(Carbon::parse('2026-11-05 00:00:00'));
        $this->assertOpen($form, '20 Nov 2026');
    }

    public function test_soft_deleted_schedules_do_not_extend_or_hide_the_effective_open_schedule(): void
    {
        $form = $this->form('Active nondeleted application');
        $active = $this->schedule($form, '2026-11-01', '2026-11-15');
        $deleted = $this->schedule($form, '2026-10-01', '2026-12-31');
        $deleted->delete();

        $this->assertSame($active->id, ClosingDate::getDeadlineByCustomFormId($form->id)?->id);
        $this->assertOpen($form, '15 Nov 2026');
    }

    public function test_workflow_alias_lookup_uses_the_same_longest_current_open_rule(): void
    {
        $form = $this->form('Alias application', 'alias-application');
        $alias = $this->schedule($form, '2026-11-01', '2026-11-30');
        $alias->update(['type' => 'custom_form_'.$form->id]);
        $this->schedule($form, '2026-11-01', '2026-11-05');

        $this->assertSame('30 Nov 2026', ClosingDateWorkflow::checkByCustomFormId($form->id)['end_date']);
        $this->assertSame('30 Nov 2026', ClosingDateWorkflow::check('custom_form_'.$form->id)['end_date']);
        $this->assertSame(ClosingDateWorkflow::STATE_OPEN, ClosingDateWorkflow::checkByCustomFormId($form->id)['state']);
    }

    public function test_major_options_follow_the_effective_schedule_without_merging_other_schedule_settings(): void
    {
        $form = $this->form('Major application');
        $long = $this->schedule($form, '2026-11-01', '2026-11-30');
        $short = $this->schedule($form, '2026-11-01', '2026-11-05');
        $longMajor = Major::query()->create(['key' => 'long', 'abbreviation' => 'LONG', 'name_en' => 'Long schedule major', 'is_active' => true]);
        $shortMajor = Major::query()->create(['key' => 'short', 'abbreviation' => 'SHORT', 'name_en' => 'Short schedule major', 'is_active' => true]);
        $long->majors()->attach($longMajor);
        $short->majors()->attach($shortMajor);

        $this->assertSame([$longMajor->id => 'LONG-Long schedule major'], Major::optionsForCustomFormId($form->id));
        $this->assertSame([$longMajor->id], $long->fresh()->majors()->pluck('majors.id')->all());
        $this->assertSame([$shortMajor->id], $short->fresh()->majors()->pluck('majors.id')->all());
    }

    public function test_profile_and_missing_rule_workflow_behavior_are_unchanged(): void
    {
        $profile = $this->form('Profile', 'profile');
        $this->schedule($profile, '2026-10-01', '2026-10-31', 'closed');
        $this->schedule($profile, '2026-12-01', '2026-12-31', 'not_open');
        $this->assertTrue(ClosingDate::isCustomFormOpen($profile->id));
        $this->assertFalse(ClosingDate::shouldShowContact($profile->id));
        $this->assertSame(ClosingDateWorkflow::STATE_OPEN, ClosingDateWorkflow::checkByCustomFormId($profile->id)['state']);
        $this->assertTrue(ClosingDateWorkflow::checkByCustomFormId($this->form('Unscheduled application')->id)['can_submit']);
    }

    public function test_december_schedules_form_one_continuous_period_and_close_on_january_first(): void
    {
        $form = $this->form('Continuous December application');
        $first = $this->schedule($form, '2026-12-01', '2026-12-20');
        $last = $this->schedule($form, '2026-12-25', '2026-12-31');
        $before = \Illuminate\Support\Facades\DB::table('closing_dates')->orderBy('id')->get()->toJson();
        $type = ClosingDate::customFormTypeKey($form->id);
        $this->travelTo(Carbon::parse('2026-11-30 23:59:59'));
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
        $this->assertSame('01 Dec 2026', ClosingDateWorkflow::checkByCustomFormId($form->id)['start_date']);

        foreach (['2026-12-01 00:00:00', '2026-12-20 23:59:59', '2026-12-21 00:00:00', '2026-12-24 23:59:59', '2026-12-25 00:00:00', '2026-12-31 23:59:59'] as $time) {
            $this->travelTo(Carbon::parse($time));
            $this->assertOpen($form, '31 Dec 2026');
            $this->assertTrue(ClosingDate::isApplicationOpen($type));
            $this->assertSame('01 Dec 2026', ClosingDateWorkflow::checkByCustomFormId($form->id)['start_date']);
            $effective = ClosingDate::getDeadlineByCustomFormId($form->id);
            $this->assertSame($last->id, $effective->id);
            $this->assertFalse($effective->isDirty());
        }

        $this->travelTo(Carbon::parse('2027-01-01 00:00:00'));
        $this->assertFalse(ClosingDate::isApplicationOpen($type));
        $this->assertFalse(ClosingDateWorkflow::checkByCustomFormId($form->id)['can_submit']);
        $this->assertFalse(ClosingDate::isCustomFormOpen($form->id));
        $this->assertTrue(ClosingDate::isCustomFormClosed($form->id));
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('closing_dates')->orderBy('id')->get()->toJson());
        $this->assertSame('2026-12-25', $last->fresh()->start_date->toDateString());
        $this->assertSame('2026-12-20', $first->fresh()->end_date->toDateString());
    }

    private function assertOpen(CustomForm $form, ?string $end): void
    {
        $state = ClosingDateWorkflow::checkByCustomFormId($form->id);
        $this->assertSame(ClosingDateWorkflow::STATE_OPEN, $state['state']);
        $this->assertTrue($state['can_see_form']);
        $this->assertTrue($state['can_open_form']);
        $this->assertTrue($state['can_submit']);
        $this->assertFalse($state['show_contact']);
        $this->assertSame($end, $state['end_date']);
        $this->assertTrue(ClosingDate::isCustomFormOpen($form->id));
        $this->assertFalse(ClosingDate::isCustomFormClosed($form->id));
        $this->assertFalse(ClosingDate::shouldShowContact($form->id));
    }

    private function form(string $name, ?string $slug = null): CustomForm
    {
        return CustomForm::query()->create(['name' => $name, 'slug' => $slug ?? 'schedule-'.uniqid(), 'is_active' => true]);
    }

    private function schedule(CustomForm $form, string $start, ?string $end, string $status = 'open'): ClosingDate
    {
        return ClosingDate::query()->create([
            'name' => 'Intake '.uniqid(), 'type' => ClosingDate::customFormTypeKey($form->id),
            'status' => $status, 'start_date' => $start, 'end_date' => $end,
        ]);
    }
}
