<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateLists\Pages\ListCandidateLists;
use App\Filament\Admin\Resources\NewStudentAccounts\Pages\ListNewStudentAccounts;
use App\Models\AccountIdentity;
use App\Models\AccountUser;
use App\Models\CandidateList;
use App\Models\NewStudentAccount;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AccountClearDataTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        FilamentActionPermissions::sync();
        $this->operator = User::query()->create([
            'registration_type' => 'admin', 'name' => 'Clear operator', 'username' => 'clear-operator',
            'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true,
        ]);
        $this->actingAs($this->operator);
        foreach (['NewStudentAccount', 'CandidateList'] as $subject) {
            foreach (['ViewAny', 'ClearData', 'RestoreAny'] as $action) {
                $this->operator->givePermissionTo(Permission::findOrCreate($action.':'.$subject, 'web'));
            }
        }
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    public function test_popup_defaults_to_soft_delete_and_bulk_restore_preserves_identity_and_history(): void
    {
        foreach (['student', 'candidate'] as $store) {
            $record = $this->account($store, 'SOFT');
            $authId = $this->authId($record);
            [$entry, $payment] = $this->history($authId, $store.'-soft');
            $before = [$entry->getRawOriginal(), $payment->getRawOriginal(), $record->password];
            $page = $this->page($store)->assertActionVisible('clear_data')
                ->assertTableBulkActionHidden('restore')
                ->mountAction('clear_data', arguments: ['selectedRecordKeys' => [$record->id]])
                ->assertActionDataSet(['deletion_mode' => 'soft']);
            $this->assertNotNull($record->fresh());
            $page->callMountedAction()->assertHasNoActionErrors()->assertCanNotSeeTableRecords([$record]);
            $this->assertNotNull(AccountIdentity::find($authId));
            $this->assertSame($before, [$entry->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal(), $this->stored($store, $record->id)->password]);
            $this->assertNotNull($this->stored($store, $record->id)->{$store === 'student' ? 'archived_at' : 'deleted_at'});

            $this->deleted($page, $store)->assertCanSeeTableRecords([$record])
                ->assertTableBulkActionVisible('restore')
                ->callTableBulkAction('restore', [$record])->assertHasNoTableBulkActionErrors();
            $this->assertNull($this->stored($store, $record->id)->{$store === 'student' ? 'archived_at' : 'deleted_at'});
            $this->page($store)->assertCanSeeTableRecords([$record])->assertTableBulkActionHidden('restore');
            if ($store === 'student') {
                $this->assertFalse((bool) $record->fresh()->is_active);
            }
        }
    }

    public function test_hard_delete_removes_only_selected_accounts_and_keeps_applications_and_payments(): void
    {
        foreach (['student', 'candidate'] as $store) {
            $record = $this->account($store, 'HARD');
            $untouched = $this->account($store, 'KEEP');
            $authId = $this->authId($record);
            [$entry, $payment] = $this->history($authId, $store.'-hard');
            DB::table('model_has_roles')->insert([
                'role_id' => Role::findOrCreate('candidate', 'web')->id,
                'model_type' => User::class, 'model_id' => $authId,
            ]);
            if ($store === 'student') {
                DB::table('ams_excel_account_receipts')->insert([
                    'source_system' => 'test', 'source_user_id' => 'hard', 'student_id' => $record->student_id,
                    'new_student_account_id' => $record->id, 'profile_entry_id' => $entry->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->page($store)->callAction('clear_data', data: ['deletion_mode' => 'hard'],
                arguments: ['selectedRecordKeys' => [$record->id, $this->operator->id]])
                ->assertHasNoActionErrors();
            $this->assertNull($this->stored($store, $record->id));
            $this->assertModelMissing(new AccountIdentity(['id' => $authId]));
            $this->assertNotNull($untouched->fresh());
            $this->assertNotNull($this->operator->fresh());
            $this->assertNotNull($entry->fresh());
            $this->assertNull($entry->fresh()->created_by);
            $this->assertNull($payment->fresh()->users_id);
            $this->assertSame('10.00', $payment->fresh()->amount_usd);
            $this->assertDatabaseMissing('model_has_roles', ['model_type' => User::class, 'model_id' => $authId]);
        }
    }

    public function test_selection_respects_search_filters_and_select_all_exclusions(): void
    {
        foreach (['student', 'candidate'] as $store) {
            $selected = $this->account($store, 'MATCH-1');
            $excluded = $this->account($store, 'MATCH-2');
            $outside = $this->account($store, 'OUTSIDE');
            $page = $this->page($store)->searchTable('MATCH');
            $page->call('clearDataFromTableSelection', [$outside->id]);
            $this->page($store)->assertCanSeeTableRecords([$selected, $excluded, $outside]);
            $page->call('clearDataFromTableSelection', [], true, [$excluded->id]);
            $this->page($store)->assertCanSeeTableRecords([$excluded, $outside])->assertCanNotSeeTableRecords([$selected]);
            $this->page($store)->searchTable('MATCH')->call('clearDataFromTableSelection');
            $this->page($store)->assertCanSeeTableRecords([$outside])->assertCanNotSeeTableRecords([$selected, $excluded]);
        }
    }

    public function test_clear_and_restore_require_separate_permissions_and_direct_calls_are_checked(): void
    {
        foreach (['student' => 'NewStudentAccount', 'candidate' => 'CandidateList'] as $store => $subject) {
            $record = $this->account($store, 'DENIED');
            $this->operator->revokePermissionTo('ClearData:'.$subject);
            $this->page($store)->assertActionHidden('clear_data')
                ->call('clearDataFromTableSelection', [$record->id])->assertForbidden();
            $this->operator->givePermissionTo('ClearData:'.$subject);
            $this->page($store)->call('clearDataFromTableSelection', [$record->id]);
            $this->operator->revokePermissionTo('RestoreAny:'.$subject);
            $this->deleted($this->page($store), $store)
                ->call('restoreSelectedAccounts', [$record->id])->assertForbidden();
        }
    }

    public function test_invalid_deletion_mode_is_rejected_and_hard_deleted_accounts_cannot_be_restored(): void
    {
        foreach (['student', 'candidate'] as $store) {
            $record = $this->account($store, 'INVALID');
            $this->page($store)->call('clearDataFromTableSelection', [$record->id], false, [], 'restore')
                ->assertHasErrors('mode');
            $this->page($store)->assertCanSeeTableRecords([$record])
                ->call('clearDataFromTableSelection', [$record->id]);
            $page = $this->deleted($this->page($store), $store);
            $page->call('clearDataFromTableSelection', [$record->id], false, [], 'hard');
            $page->call('restoreSelectedAccounts', [$record->id]);
            $this->assertNull($this->stored($store, $record->id));
        }
    }

    public function test_student_active_filter_combines_with_account_state_and_limits_clear_data(): void
    {
        $active = $this->account('student', 'FILTER-ACTIVE');
        $inactive = $this->account('student', 'FILTER-INACTIVE');
        $inactive->update(['is_active' => false]);
        $deleted = $this->account('student', 'FILTER-DELETED');
        $this->page('student')->call('clearDataFromTableSelection', [$deleted->id]);

        $page = $this->page('student')->filterTable('is_active', '1')
            ->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$inactive, $deleted]);
        $page->filterTable('is_active', '0')
            ->assertCanSeeTableRecords([$inactive])->assertCanNotSeeTableRecords([$active, $deleted]);
        $page->filterTable('account_state', 'deleted')
            ->assertCanSeeTableRecords([$deleted])->assertCanNotSeeTableRecords([$active, $inactive]);
        $page->filterTable('account_state', null)->filterTable('is_active', null)
            ->assertCanSeeTableRecords([$active, $inactive])->assertCanNotSeeTableRecords([$deleted]);
        $page->filterTable('is_active', '1')->call('clearDataFromTableSelection');
        $this->page('student')->assertCanSeeTableRecords([$inactive])->assertCanNotSeeTableRecords([$active, $deleted]);
    }

    public function test_soft_delete_ends_an_existing_authenticated_session(): void
    {
        foreach (['student', 'candidate'] as $store) {
            $record = $this->account($store, 'SESSION');
            $login = AccountUser::findOrFail($this->authId($record));
            $this->page($store)->call('clearDataFromTableSelection', [$record->id]);
            // Model cached by a session that started before the staff deletion.
            Auth::setUser($login);
            $this->withSession(['clear_data_marker' => 'old session'])
                ->get('/dashboard')->assertRedirect('/login')->assertSessionMissing('clear_data_marker');
            $this->assertGuest();
            $this->actingAs($this->operator);
        }
    }

    private function account(string $store, string $name): NewStudentAccount|CandidateList
    {
        if ($store === 'student') {
            return NewStudentAccount::create(['student_id' => $name, 'first_name_latin' => $name, 'last_name_latin' => 'TEST', 'is_active' => true]);
        }

        return CandidateList::create(['name' => $name, 'name_latin' => $name, 'username' => strtolower($name), 'password' => 'password', 'is_active' => true]);
    }

    private function authId($record): int
    {
        return $record instanceof NewStudentAccount ? $record->auth_id : $record->id;
    }

    private function stored(string $store, int $id): ?object
    {
        return DB::table($store === 'student' ? 'new_student_accounts' : 'users')->where('id', $id)->first();
    }

    private function page(string $store)
    {
        return Livewire::test($store === 'student' ? ListNewStudentAccounts::class : ListCandidateLists::class);
    }

    private function deleted($page, string $store)
    {
        return $page->filterTable($store === 'student' ? 'account_state' : 'trashed', 'deleted');
    }

    private function history(int $authId, string $slug): array
    {
        $form = CustomForm::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        $entry = CustomFormEntry::create(['custom_form_id' => $form->id, 'created_by' => $authId, 'data' => ['name' => 'Preserved']]);
        $payment = Payment::create(['users_id' => $authId, 'form_id' => $form->id, 'custom_form_entry_id' => $entry->id, 'amount_usd' => 10, 'amount_kh' => 40000]);

        return [$entry->refresh(), $payment->refresh()];
    }
}
