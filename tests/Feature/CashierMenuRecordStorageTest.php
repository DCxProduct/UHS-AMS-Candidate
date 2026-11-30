<?php

namespace Tests\Feature;

use App\Enums\WorkflowStageType;
use App\Filament\Admin\Resources\Payments\Pages\ListPayments;
use App\Filament\Admin\Resources\PaymentStatusLists\Pages\ListPaymentStatusLists;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowNotification;
use App\Services\CandidatePaymentRecorder;
use App\Support\CashierMenuRecordStorage;
use App\Support\WorkflowStageProgression;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CashierMenuRecordStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::fake();
        Mail::fake();
        $admin = User::create(['registration_type' => 'admin', 'name' => 'Cashier storage admin', 'username' => 'cashier-storage-admin', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    public static function menus(): array
    {
        return [
            'payments' => [ListPayments::class, 'payment_list_records', 'records_cleared_at'],
            'payment status' => [ListPaymentStatusLists::class, 'payment_status_list_records', 'payment_status_lists_deleted_at'],
        ];
    }

    #[DataProvider('menus')]
    public function test_clear_physically_deletes_only_the_menu_row_and_does_not_rewind_or_reopen_payment(string $pageClass, string $table, string $marker): void
    {
        [$form, $entry, $payment] = $this->fixture();
        $record = $table === 'payment_list_records' ? $payment : $entry;
        $before = [$entry->fresh()->getAttributes(), $payment->fresh()->getAttributes()];
        $this->assertDatabaseHas($table, ['id' => $record->id]);
        Livewire::test($pageClass)->callAction('clear_data', arguments: ['selectedRecordKeys' => [$record->id]])
            ->assertHasNoActionErrors()->assertCanNotSeeTableRecords([$record]);
        $this->assertDatabaseMissing($table, ['id' => $record->id]);
        $after = [$entry->fresh()->getAttributes(), $payment->fresh()->getAttributes()];
        $index = $table === 'payment_list_records' ? 1 : 0;
        $this->assertNotNull($after[$index][$marker]);
        unset($before[$index][$marker], $after[$index][$marker]);
        $this->assertSame($before, $after);
        $this->assertSame(WorkflowStageType::AwaitingResults, WorkflowStageProgression::currentType($entry->fresh()));

        if ($table === 'payment_list_records') {
            Livewire::test(ListPaymentStatusLists::class)->assertCanSeeTableRecords([$entry])
                ->assertTableColumnStateSet('status_payt', 'paid', $entry)->assertTableActionHidden('pay', $entry);
        } else {
            Livewire::test(ListPayments::class)->assertCanSeeTableRecords([$payment]);
            $this->assertDatabaseHas('payment_list_records', ['id' => $payment->id]);
        }
        try {
            app(CandidatePaymentRecorder::class)->record(['custom_form_entry_id' => $entry->id, 'receipt_number' => 'DUPLICATE', 'amount_usd' => 10, 'datetime_pay' => now()]);
            $this->fail('Clearing a cashier menu must not permit another payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('receipt_number', $exception->errors());
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertModelExists($form);
        $this->assertDatabaseCount('payments', 1);
    }

    #[DataProvider('menus')]
    public function test_source_updates_do_not_recreate_deleted_menu_rows_and_new_records_still_appear(string $pageClass, string $table, string $marker): void
    {
        [$form, $entry, $payment] = $this->fixture();
        $record = $table === 'payment_list_records' ? $payment : $entry;
        Livewire::test($pageClass)->call('clearDataFromTableSelection', [$record->id]);
        DB::table('custom_form_entries')->where('id', $entry->id)->update(['review_note' => 'Later workflow update']);
        $payment->forceFill(['description' => 'Later receipt update'])->saveQuietly();
        $form->update(['is_active' => false]);
        $form->update(['is_active' => true]);
        $this->assertDatabaseMissing($table, ['id' => $record->id]);

        [, $newEntry, $newPayment] = $this->fixture();
        $newRecord = $table === 'payment_list_records' ? $newPayment : $newEntry;
        $this->assertDatabaseHas($table, ['id' => $newRecord->id]);
        Livewire::test($pageClass)->assertCanSeeTableRecords([$newRecord])->assertCanNotSeeTableRecords([$record]);
    }

    #[DataProvider('menus')]
    public function test_delete_and_source_marker_roll_back_together(string $pageClass, string $table, string $marker): void
    {
        [, $entry, $payment] = $this->fixture();
        $record = $table === 'payment_list_records' ? $payment : $entry;
        DB::beginTransaction();
        $this->assertSame(1, CashierMenuRecordStorage::clear($record->newQuery()->whereKey($record->id)));
        $this->assertDatabaseMissing($table, ['id' => $record->id]);
        DB::rollBack();
        $this->assertDatabaseHas($table, ['id' => $record->id]);
        $this->assertNull($record->fresh()->getAttribute($marker));
    }

    public function test_migration_backfills_existing_rows_and_keeps_previously_cleared_rows_out(): void
    {
        $migration = require database_path('migrations/2026_11_30_000001_create_cashier_menu_records.php');
        $migration->down();
        [, $visibleEntry, $visiblePayment] = $this->fixture();
        [, $hiddenEntry, $hiddenPayment] = $this->fixture();
        DB::table('custom_form_entries')->where('id', $hiddenEntry->id)->update(['payment_status_lists_deleted_at' => now()]);
        DB::table('payments')->where('id', $hiddenPayment->id)->update(['records_cleared_at' => now()]);
        $before = [$hiddenEntry->fresh()->getAttributes(), $hiddenPayment->fresh()->getAttributes()];
        $migration->up();
        $this->assertDatabaseHas('payment_status_list_records', ['id' => $visibleEntry->id]);
        $this->assertDatabaseHas('payment_list_records', ['id' => $visiblePayment->id]);
        $this->assertDatabaseMissing('payment_status_list_records', ['id' => $hiddenEntry->id]);
        $this->assertDatabaseMissing('payment_list_records', ['id' => $hiddenPayment->id]);
        $this->assertSame($before, [$hiddenEntry->fresh()->getAttributes(), $hiddenPayment->fresh()->getAttributes()]);
    }

    private function fixture(): array
    {
        $candidate = User::create(['registration_type' => 'student', 'name' => 'Storage candidate', 'username' => 'storage-candidate-'.uniqid(), 'password' => 'password', 'date_of_birth' => '2000-01-01', 'is_active' => true]);
        $form = CustomForm::create(['name' => 'Cashier storage application', 'slug' => 'cashier-storage-'.uniqid(), 'is_active' => true, 'requires_payment' => true]);
        $workflow = WorkflowNotification::create(['name' => 'Stable paid workflow', 'stages' => collect([
            WorkflowStageType::Payment, WorkflowStageType::AwaitingResults, WorkflowStageType::Completed,
        ])->map(fn (WorkflowStageType $stage): array => ['type' => 'stage', 'data' => [
            'stage_type' => $stage->value, 'stage_name' => $stage->label(), 'responsible_role' => ['admin'],
            'payment_source' => 'system', 'notification_channels' => ['system'],
        ]])->all()]);
        $workflow->forms()->attach($form);
        $entry = CustomFormEntry::create(['custom_form_id' => $form->id, 'created_by' => $candidate->id, 'review_status' => 'pending', 'data' => ['registration_status' => 'pending']]);
        $payment = app(CandidatePaymentRecorder::class)->record(['custom_form_entry_id' => $entry->id, 'receipt_number' => 'CASHIER-STORAGE-'.$entry->id, 'amount_usd' => 10, 'datetime_pay' => now()]);

        return [$form, $entry->fresh(), $payment->fresh()];
    }
}
