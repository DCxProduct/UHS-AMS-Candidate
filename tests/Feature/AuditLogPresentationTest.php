<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogExcelExport;
use App\Support\AuditLogger;
use App\Support\AuditValueChanges;
use App\Support\LocalizedDate;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuditLogPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $this->actingAs($this->actor('audit_exporter', ['ViewAny:AuditLog', 'DownloadExcel:AuditLog']));
    }

    public function test_changes_show_only_changed_fields_with_safe_nested_and_legacy_values(): void
    {
        $record = new AuditLog([
            'action' => 'updated',
            'old_values' => ['roles' => ['cashier'], 'unchanged' => 'same', 'updated_at' => 'old', 'password' => 'old-password',
                'data' => json_encode(['name' => 'Old', 'email' => 'same@test.invalid', 'nested' => ['privateKey' => 'old-key', 'status' => 'pending']])],
            'new_values' => ['roles' => ['finance'], 'unchanged' => 'same', 'updated_at' => 'new', 'password' => 'new-password',
                'data' => json_encode(['name' => 'New', 'email' => 'same@test.invalid', 'nested' => ['privateKey' => 'new-key', 'status' => 'approved']])],
        ]);
        $this->assertSame(['Role: cashier → finance', 'Name: Old → New', 'Nested · Status: pending → approved'], AuditValueChanges::forRecord($record));
        $record->old_values = ['is_active' => 0, 'name' => null];
        $record->new_values = ['is_active' => 1, 'name' => ''];
        $this->assertSame(['Active: No → Yes', 'Name: — → (empty)'], AuditValueChanges::forRecord($record));
    }

    public function test_permission_changes_show_only_added_and_removed_grants(): void
    {
        $record = new AuditLog([
            'old_values' => ['permissions' => ['ViewAny:SystemUser', 'Update:SystemUser']],
            'new_values' => ['permissions' => ['DownloadExcel:AuditLog', 'ViewAny:SystemUser']],
        ]);
        $lines = AuditValueChanges::forRecord($record);
        $this->assertCount(2, $lines);
        $this->assertStringNotContainsString('Read', implode('\n', $lines));
        $this->assertStringContainsString('Update (System User): Yes → No', $lines[0]);
        $this->assertStringContainsString('Download Excel (Audit Log): No → Yes', $lines[1]);
        $record->old_values = ['roles' => ['cashier', 'finance'], 'status' => 'pending'];
        $record->new_values = ['roles' => ['finance', 'cashier'], 'status' => 'pending'];
        $this->assertSame([], AuditValueChanges::forRecord($record));
    }

    public function test_missing_snapshots_and_non_mutating_actions_have_no_invented_changes(): void
    {
        foreach ([['action' => 'downloaded'], ['action' => 'created', 'new_values' => ['name' => 'New']],
            ['action' => 'updated', 'old_values' => ['password' => 'old'], 'new_values' => ['password' => 'new']]] as $attributes) {
            $this->assertSame([], AuditValueChanges::forRecord(new AuditLog($attributes)));
        }
    }

    public function test_role_editor_offers_audit_view_excel_export_and_separate_backup_permissions(): void
    {
        $this->actingAs($this->actor('audit_role_editor', ['ViewAny:Role', 'Update:Role']));
        $role = Role::findByName('audit_exporter', 'web');
        $before = $role->permissions()->pluck('name')->sort()->values()->all();
        $page = Livewire::test(EditRole::class, ['record' => $role->id])->assertSuccessful();
        $field = collect($page->instance()->form->getFlatFields())->first(fn ($field): bool => $field instanceof CheckboxList
            && $field->getName() === AuditLogResource::class);
        $this->assertNotNull($field);
        $this->assertEqualsCanonicalizing(['ViewAny:AuditLog', 'DownloadExcel:AuditLog', 'ManageBackups:AuditLog'], array_keys($field->getOptions()));
        $this->assertSame($before, $role->permissions()->pluck('name')->sort()->values()->all());
    }

    public function test_table_displays_inline_changes_ip_and_escapes_html_in_both_languages(): void
    {
        $record = $this->audit('2026-12-15 10:00:00', [
            'old_values' => ['status' => 'pending', 'name' => '<script>old()</script>'],
            'new_values' => ['status' => 'approved', 'name' => '<img src=x onerror=alert(1)>'],
            'ip_address' => '2001:db8::5',
        ]);
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords([$record])
                ->assertSee(__('audit_logs.fields.changes'))->assertSee('pending → approved')->assertSee('2001:db8::5')
                ->assertDontSeeHtml('<script>old()</script>')->assertDontSeeHtml('<img src=x onerror=alert(1)>')
                ->assertTableActionDoesNotExist('audit_details', record: $record);
            $this->assertSame(['created_at', 'actor_name', 'module', 'action', 'value_changes', 'ip_address'], array_keys($page->instance()->getTable()->getColumns()));
        }
    }

    public function test_date_range_is_inclusive_and_works_with_search_module_and_action(): void
    {
        $first = $this->audit('2026-12-01 00:00:00');
        $last = $this->audit('2026-12-02 23:59:59');
        $outside = $this->audit('2026-11-30 23:59:59');
        $other = $this->audit('2026-12-02 12:00:00', ['module' => 'System Users']);
        $login = $this->audit('2026-12-02 12:00:00', ['action' => 'login']);
        Livewire::test(ListAuditLogs::class)
            ->filterTable('audit_log_filters', ['from_date' => '2026-12-01', 'to_date' => '2026-12-02', 'module' => 'Payments', 'action' => 'updated'])
            ->searchTable('auditor')
            ->assertCanSeeTableRecords([$first, $last])->assertCanNotSeeTableRecords([$outside, $other, $login]);
        Livewire::test(ListAuditLogs::class)->searchTable('receipt-123')->assertCanSeeTableRecords([$first, $last]);
        Livewire::test(ListAuditLogs::class)->searchTable('203.0.113.9')->assertCanSeeTableRecords([$first, $last]);
    }

    public function test_excel_exports_all_matching_pages_with_safe_values_and_without_exporting_itself(): void
    {
        for ($index = 0; $index < 12; $index++) {
            $this->audit('2026-12-02 12:00:00', ['actor_name' => 'Auditor '.$index]);
        }
        $this->audit('2026-12-03 12:00:00', ['actor_name' => 'Outside range']);
        $this->audit('2026-12-02 12:00:00', ['action' => 'login']);
        $this->audit('2026-12-02 12:00:00', ['module' => 'System Users']);
        $page = Livewire::test(ListAuditLogs::class)->set('tableRecordsPerPage', 5)
            ->filterTable('audit_log_filters', ['from_date' => '2026-12-02', 'to_date' => '2026-12-02', 'module' => 'Payments', 'action' => 'updated'])
            ->searchTable('auditor')->callAction('download_excel')->assertFileDownloaded();
        $xlsx = base64_decode(data_get($page->effects, 'download.content'), true);
        $rows = $this->excelRows($xlsx);
        $this->assertCount(13, $rows);
        $this->assertSame('Before → After', $rows[0][6]);
        $this->assertStringNotContainsString('secret-never-show', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Outside range', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Status: pending → approved', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $export = AuditLog::where('action', 'downloaded')->latest('id')->firstOrFail();
        $this->assertSame(12, $export->metadata['count']);
        $this->assertSame('auditor', $export->metadata['search']);
        $this->assertSame('xlsx', $export->metadata['format']);
        $page = Livewire::test(ListAuditLogs::class)->call('downloadExcel')->assertFileDownloaded();
        $unfiltered = $this->excelRows(base64_decode(data_get($page->effects, 'download.content'), true));
        $this->assertCount(AuditLog::whereNotIn('action', ['login', 'logout'])->count(), $unfiltered);
    }

    public function test_excel_neutralizes_formulas_preserves_khmer_and_redacts_legacy_secrets(): void
    {
        $this->audit('2026-12-15 10:00:00', [
            'actor_name' => '=SUM(1,2)', 'actor_role' => '@formula', 'module' => ' +formula',
            'old_values' => ['name' => 'សុខ', 'password' => 'old-secret'],
            'new_values' => ['name' => 'ដារា', 'password' => 'new-secret'],
        ]);
        $page = Livewire::test(ListAuditLogs::class)->call('downloadExcel');
        $xlsx = base64_decode(data_get($page->effects, 'download.content'), true);
        $rows = $this->excelRows($xlsx);
        $this->assertSame('=SUM(1,2)', $rows[1][1]);
        $this->assertSame('@formula', $rows[1][2]);
        $this->assertSame(' +formula', $rows[1][3]);
        $this->assertStringContainsString('សុខ → ដារា', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('old-secret', json_encode($rows));
        $this->assertStringNotContainsString('new-secret', json_encode($rows));
        $xpath = $this->sheetXPath($xlsx);
        $this->assertSame(0, $xpath->query('//*[local-name()="f"]')->length);
    }

    public function test_excel_uses_requested_date_format_with_correct_am_pm_in_both_languages(): void
    {
        config()->set('app.timezone', 'Asia/Phnom_Penh');
        foreach (['2026-12-28 13:36:00', '2026-12-28 00:05:00', '2026-12-28 12:05:00'] as $date) {
            $this->audit($date);
        }
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(ListAuditLogs::class)->filterTable('audit_log_filters', ['action' => 'updated'])
                ->call('downloadExcel')->assertFileDownloaded();
            $this->assertSame('កំណត់ហេតុសកម្មភាព '.now()->format('d-m-Y').'.xlsx', data_get($page->effects, 'download.name'));
            $rows = $this->excelRows(base64_decode(data_get($page->effects, 'download.content'), true));
            $this->assertEqualsCanonicalizing(
                ['28-Dec-2026 1:36 PM', '28-Dec-2026 12:05 AM', '28-Dec-2026 12:05 PM'],
                array_column(array_slice($rows, 1), 0),
            );
        }
        $utc = new \DateTimeImmutable('2026-12-28T06:36:00+00:00');
        $this->assertSame('28-Dec-2026 1:36 PM', LocalizedDate::auditDateTime($utc, 'd-M-Y g:i A'));
        $this->assertSame('28-Dec-2026 13:36:00', LocalizedDate::auditDateTime($utc));
    }

    public function test_excel_requires_both_view_and_export_permission_for_direct_calls(): void
    {
        foreach ([['ViewAny:AuditLog'], ['DownloadExcel:AuditLog']] as $index => $permissions) {
            $this->actingAs($this->actor('restricted_'.$index, $permissions));
            try {
                app(AuditLogExcelExport::class)->download(AuditLog::query());
                $this->fail('Excel export must reject missing permissions.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
    }

    public function test_invalid_date_ranges_do_not_expand_the_export_to_unfiltered_history(): void
    {
        $record = $this->audit('2026-12-01 10:00:00');
        foreach ([['from_date' => '2026-02-31'], ['to_date' => 'invalid'], ['from_date' => '2026-12-03', 'to_date' => '2026-12-01']] as $filters) {
            $page = Livewire::test(ListAuditLogs::class)->filterTable('audit_log_filters', $filters)
                ->assertCanNotSeeTableRecords([$record])->call('downloadExcel');
            $this->assertCount(1, $this->excelRows(base64_decode(data_get($page->effects, 'download.content'), true)));
        }
    }

    public function test_request_ip_is_recorded_but_untrusted_forwarded_headers_and_auth_events_are_not(): void
    {
        request()->server->set('REMOTE_ADDR', '203.0.113.25');
        request()->headers->set('X-Forwarded-For', '198.51.100.1');
        AuditLogger::log('updated', oldValues: ['status' => 'pending'], newValues: ['status' => 'approved']);
        $this->assertSame('203.0.113.25', AuditLog::latest('id')->value('ip_address'));
        $before = AuditLog::count();
        AuditLogger::log('login');
        AuditLogger::log('logout');
        $this->assertSame($before, AuditLog::count());
        $this->assertNull($this->audit('2026-12-01 10:00:00', ['ip_address' => null])->ip_address);
    }

    public function test_ip_migration_keeps_historical_rows_and_is_safe_to_run_twice(): void
    {
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('ip_address'));
        $record = AuditLog::forceCreate(['module' => 'Payments', 'action' => 'updated', 'old_values' => ['status' => 'pending'], 'new_values' => ['status' => 'approved']]);
        $before = $record->fresh()->getAttributes();
        $migration = require database_path('migrations/2026_12_28_000001_add_request_ip_to_audit_logs.php');
        $migration->up();
        $migration->up();
        $this->assertNull($record->fresh()->ip_address);
        $this->assertSame($before, Arr::except($record->fresh()->getAttributes(), ['ip_address']));
    }

    public function test_ip_capture_does_not_block_account_saves_when_ip_or_column_is_unavailable(): void
    {
        $account = $this->actor('ip_workflow_account', []);
        $before = $account->fresh()->getAttributes();
        $roles = $account->getRoleNames()->all();
        foreach (['203.0.113.25', 'invalid-ip'] as $index => $ip) {
            request()->server->set('REMOTE_ADDR', $ip);
            $account->update(['phone' => '01045678'.$index]);
            $this->assertSame('01045678'.$index, $account->fresh()->phone);
            $this->assertSame($index === 0 ? $ip : null, AuditLog::latest('id')->value('ip_address'));
        }

        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('ip_address'));
        try {
            $account->update(['phone' => '010456782']);
            $this->assertSame('010456782', $account->fresh()->phone);
            $this->assertDatabaseHas('audit_logs', ['action' => 'updated', 'metadata->target_id' => $account->id]);
            $this->assertSame(Arr::except($before, ['phone', 'updated_at']), Arr::except($account->fresh()->getAttributes(), ['phone', 'updated_at']));
            $this->assertSame($roles, $account->fresh()->getRoleNames()->all());
        } finally {
            $migration = require database_path('migrations/2026_12_28_000001_add_request_ip_to_audit_logs.php');
            $migration->up();
        }
    }

    public function test_excel_has_readable_column_widths_wrapped_changes_and_a_frozen_header(): void
    {
        $this->audit('2026-12-28 13:36:00', [
            'old_values' => ['name' => 'Old', 'status' => 'pending'],
            'new_values' => ['name' => str_repeat('Changed text ', 20), 'status' => 'approved'],
        ]);
        $page = Livewire::test(ListAuditLogs::class)->assertActionVisible('download_excel')
            ->assertActionDoesNotExist('download_csv')->call('downloadExcel')->assertFileDownloaded();
        $this->assertStringEndsWith('.xlsx', data_get($page->effects, 'download.name'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', data_get($page->effects, 'download.contentType'));
        $bytes = base64_decode(data_get($page->effects, 'download.content'), true);
        $xpath = $this->sheetXPath($bytes);
        $this->assertGreaterThanOrEqual(28, (float) $xpath->evaluate('string(//*[local-name()="col"][@min="1"]/@width)'));
        $this->assertSame('frozen', $xpath->evaluate('string(//*[local-name()="pane"]/@state)'));
        $this->assertSame('A2', $xpath->evaluate('string(//*[local-name()="pane"]/@topLeftCell)'));
        $this->assertSame('A1:H2', $xpath->evaluate('string(//*[local-name()="autoFilter"]/@ref)'));
        $this->assertGreaterThan(28, (float) $xpath->evaluate('string(//*[local-name()="row"][@r="2"]/@ht)'));
        $styles = $this->sheetXPath($bytes, 'xl/styles.xml');
        $this->assertSame('1', $styles->evaluate('string(//*[local-name()="cellXfs"]/*[local-name()="xf"][13]/*[local-name()="alignment"]/@wrapText)'));
        $this->assertSame('28-Dec-2026 1:36 PM', $this->excelRows($bytes)[1][0]);
    }

    public function test_excel_rejects_oversized_cell_data_without_a_false_success_audit(): void
    {
        $this->audit('2026-12-01 10:00:00', ['old_values' => ['note' => 'Short'], 'new_values' => ['note' => str_repeat('x', 32768)]]);
        $before = AuditLog::where('action', 'downloaded')->count();
        $this->expectException(ValidationException::class);
        try {
            app(AuditLogExcelExport::class)->download(AuditLog::query());
        } finally {
            $this->assertSame($before, AuditLog::where('action', 'downloaded')->count());
        }
    }

    private function actor(string $name, array $permissions): User
    {
        $user = User::forceCreate([
            'registration_type' => 'admin', 'name' => $name, 'username' => $name,
            'email' => $name.'@example.test', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true,
        ]);
        $role = Role::findOrCreate($name, 'web');
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $user->assignRole($role);

        return $user;
    }

    private function audit(string $date, array $attributes = []): AuditLog
    {
        return AuditLog::forceCreate([...[
            'actor_name' => 'Auditor', 'actor_role' => 'audit_exporter', 'module' => 'Payments', 'action' => 'updated',
            'description' => 'Reviewed receipt-123', 'ip_address' => '203.0.113.9',
            'old_values' => ['status' => 'pending', 'password' => 'secret-never-show'],
            'new_values' => ['status' => 'approved', 'password' => 'secret-never-show'],
            'created_at' => $date, 'updated_at' => $date,
        ], ...$attributes]);
    }

    private function excelRows(string $bytes): array
    {
        $xpath = $this->sheetXPath($bytes);
        $rows = [];
        foreach ($xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
            $cells = [];
            foreach ($xpath->query('./*[local-name()="c"]', $row) as $cell) {
                $this->assertSame('inlineStr', $cell->getAttribute('t'));
                $cells[] = $cell->textContent;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    private function sheetXPath(string $bytes, string $part = 'xl/worksheets/sheet1.xml'): \DOMXPath
    {
        $this->assertStringStartsWith('PK', $bytes);
        $path = tempnam(sys_get_temp_dir(), 'audit-xlsx-test-');
        try {
            file_put_contents($path, $bytes);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path));
            try {
                $xml = $zip->getFromName($part);
                $this->assertNotFalse($xml);
            } finally {
                $zip->close();
            }
            $document = new \DOMDocument;
            $this->assertTrue($document->loadXML($xml));

            return new \DOMXPath($document);
        } finally {
            @unlink($path);
        }
    }
}
