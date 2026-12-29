<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\SystemUsers\Pages\EditSystemUser;
use App\Filament\Admin\Resources\SystemUsers\Pages\ListSystemUsers;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\SystemUserSpreadsheetService;
use App\Support\FilamentActionPermissions;
use App\Support\OfficialReport;
use App\Support\SpreadsheetRowReader;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SystemUserManagementTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['first_name_kh', 'last_name_kh', 'first_name_latin', 'last_name_latin', 'email', 'phone', 'role', 'password', 'is_active'];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        FilamentActionPermissions::sync();
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('registrar', 'web');
        $actor = $this->actor('manager');
        $actor->assignRole('admin');
        $this->actingAs($actor);
    }

    public function test_xlsx_import_creates_linked_staff_accounts_with_hashed_passwords_and_leading_zero_phones(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'system-users-test-');
        try {
            OfficialReport::writeXlsx($path, [['name' => 'System Users', 'rows' => [self::HEADERS, $this->row()]]]);
            $file = new UploadedFile($path, 'staff.xlsx', null, null, true);
            $this->assertSame(1, app(SystemUserSpreadsheetService::class)->import($file));
            $staff = SystemUser::where('phone', '010999100')->sole();
            $this->assertSame('SOK', $staff->first_name_latin);
            $this->assertSame(['registrar'], $staff->roles);
            $this->assertTrue(Hash::check('StaffPassword123!', $staff->password));
            $login = $staff->findLinkedLoginUser();
            $this->assertNotNull($login);
            $this->assertTrue(Hash::check('StaffPassword123!', $login->password));
            $this->assertSame('admin', $login->registration_type);
            $this->assertTrue($login->hasRole('registrar'));
            $this->assertSame(1, AuditLog::where('action', 'imported')->where('module', 'System Users')->sole()->metadata['count']);
            $this->assertStringNotContainsString('StaffPassword123!', AuditLog::all()->toJson());
        } finally {
            @unlink($path);
        }
    }

    public function test_invalid_later_row_rolls_back_both_account_tables(): void
    {
        try {
            app(SystemUserSpreadsheetService::class)->import($this->csv([
                $this->row(),
                $this->row(email: 'second@example.test', phone: '010999101', role: 'faculty_dean'),
            ]));
            $this->fail('Expected an invalid role to fail.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('3', $exception->errors()['file'][0]);
        }
        $this->assertDatabaseMissing('system_users', ['phone' => '010999100']);
        $this->assertDatabaseMissing('users', ['email' => 'staff@example.test']);
    }

    public function test_duplicate_identifiers_in_the_file_roll_back_every_row(): void
    {
        $this->expectException(ValidationException::class);
        try {
            app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row(), $this->row()]));
        } finally {
            $this->assertDatabaseMissing('system_users', ['phone' => '010999100']);
            $this->assertDatabaseMissing('users', ['email' => 'staff@example.test']);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'imported']);
        }
    }

    public function test_import_cannot_overwrite_an_existing_login_or_password(): void
    {
        $existing = $this->actor('existing');
        $existing->forceFill(['email' => 'staff@example.test'])->save();
        $hash = $existing->password;
        $this->expectException(ValidationException::class);
        try {
            app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row()]));
        } finally {
            $this->assertSame($hash, $existing->fresh()->password);
            $this->assertDatabaseMissing('system_users', ['phone' => '010999100']);
        }
    }

    public function test_inactive_import_is_synced_and_candidate_roles_are_rejected(): void
    {
        $row = $this->row();
        $row[8] = '0';
        app(SystemUserSpreadsheetService::class)->import($this->csv([$row]));
        $staff = SystemUser::where('phone', '010999100')->sole();
        $this->assertFalse($staff->is_active);
        $this->assertFalse($staff->findLinkedLoginUser()->is_active);

        $this->expectException(ValidationException::class);
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row(email: 'candidate@example.test', phone: '010999102', role: 'candidate')]));
    }

    public function test_export_and_template_preserve_text_and_never_contain_passwords(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row()]));
        $service = app(SystemUserSpreadsheetService::class);
        foreach ([false, true] as $template) {
            $response = $service->download(SystemUser::where('phone', '010999100')->get(), template: $template);
            $this->assertStringContainsString(
                $template ? 'system-users-template.xlsx' : 'អ្នកប្រើប្រាស់ប្រព័ន្ធ '.now()->format('d-m-Y').'.xlsx',
                rawurldecode($response->headers->get('Content-Disposition')),
            );
            $audit = AuditLog::where('action', 'downloaded')->latest('id')->firstOrFail();
            $this->assertSame($template, $audit->metadata['template']);
            $this->assertSame($template ? 0 : 1, $audit->metadata['count']);
            $path = $response->getFile()->getPathname();
            try {
                $zip = new \ZipArchive;
                $this->assertTrue($zip->open($path));
                $document = new \DOMDocument;
                $this->assertTrue($document->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')));
                $zip->close();
                $xpath = new \DOMXPath($document);
                $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $this->assertSame('A2', $xpath->evaluate('string(//s:pane[@state="frozen"]/@topLeftCell)'));
                $this->assertSame($template ? 'A1:I1' : 'A1:J2', $xpath->evaluate('string(//s:autoFilter/@ref)'));
                $this->assertSame('4', $xpath->evaluate('string(//s:c[@r="A1"]/@s)'));
                $this->assertSame('34', $xpath->evaluate('string(//s:row[@r="1"]/@ht)'));
                $this->assertSame(0, $xpath->query('//s:f')->length);
                if (! $template) {
                    $this->assertSame('12', $xpath->evaluate('string(//s:c[@r="A2"]/@s)'));
                    $this->assertSame('30', $xpath->evaluate('string(//s:col[@min="10"]/@width)'));
                }
                $file = new UploadedFile($path, 'users.xlsx', null, null, true);
                $rows = app(SpreadsheetRowReader::class)->read($file);
                $this->assertSame($template ? 1 : 2, count($rows));
                if (! $template) {
                    $this->assertSame('010999100', $rows[2][5]);
                    $this->assertSame('', $rows[2][7]);
                    $this->assertStringNotContainsString('StaffPassword123!', json_encode($rows));
                }
                $roles = app(SpreadsheetRowReader::class)->read($file, 'Roles');
                $this->assertContains('registrar', array_column($roles, 0));
                $this->assertNotContains('candidate', array_column($roles, 0));
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_export_dates_match_audit_timezone_and_format_in_both_languages_without_changing_accounts(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row()]));
        $staff = SystemUser::where('phone', '010999100')->sole();
        $before = $staff->getRawOriginal();
        $previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Phnom_Penh']);
        date_default_timezone_set('UTC');
        try {
            $records = [];
            foreach (['2026-12-28 06:36:00', '2026-12-27 17:00:00', '2026-12-28 05:00:00', null] as $date) {
                $record = clone $staff;
                $record->last_login_at = $date;
                $record->first_name_latin = '=HYPERLINK("https://example.test")';
                $records[] = $record;
            }
            foreach (['en', 'km'] as $locale) {
                app()->setLocale($locale);
                $response = app(SystemUserSpreadsheetService::class)->download($records);
                $path = $response->getFile()->getPathname();
                try {
                    $rows = app(SpreadsheetRowReader::class)->read(new UploadedFile($path, 'users.xlsx', null, null, true));
                    $this->assertSame(['28-Dec-2026 1:36 PM', '28-Dec-2026 12:00 AM', '28-Dec-2026 12:00 PM', ''], array_column(array_slice($rows, 1), 9));
                    $this->assertSame('010999100', $rows[2][5]);
                    $this->assertSame('', $rows[2][7]);
                    $this->assertSame('=HYPERLINK("https://example.test")', $rows[2][2]);
                    $zip = new \ZipArchive;
                    $this->assertTrue($zip->open($path));
                    $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet1.xml'));
                    $zip->close();
                } finally {
                    @unlink($path);
                }
            }
            $this->assertSame($before, $staff->fresh()->getRawOriginal());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function test_read_only_user_cannot_import_or_export(): void
    {
        $actor = $this->actor('viewer');
        $actor->givePermissionTo(Permission::findOrCreate('ViewAny:SystemUser', 'web'));
        $this->actingAs($actor);
        Livewire::test(ListSystemUsers::class)
            ->assertActionHidden('import_excel')
            ->assertActionDoesNotExist('download_template')
            ->assertActionHidden('download_excel')
            ->assertTableBulkActionDoesNotExist('download_excel')
            ->call('mountAction', 'import_excel')->assertActionNotMounted();

        $this->assertFalse($actor->fresh()->hasEffectiveRole('admin'));
        $this->assertSame([], SystemUser::where('username', 'viewer')->sole()->roles);

        $this->expectException(HttpException::class);
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row()]));
    }

    public function test_import_modal_uploads_a_csv_and_reports_validation_errors_in_the_modal(): void
    {
        Livewire::test(ListSystemUsers::class)
            ->mountAction('import_excel')
            ->fillForm(['file' => $this->csv([$this->row()])->mimeType('text/csv')])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified();
        $this->assertDatabaseHas('system_users', ['phone' => '010999100']);

        Livewire::test(ListSystemUsers::class)
            ->mountAction('import_excel')
            ->fillForm(['file' => $this->csv([$this->row()])->mimeType('text/csv')])
            ->callMountedAction()
            ->assertHasActionErrors(['file']);
    }

    public function test_header_export_respects_search_filters_and_server_selection(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([
            $this->row(), $this->row(email: 'other@example.test', phone: '010999101'),
        ]));
        $staff = SystemUser::where('phone', '010999100')->sole();
        foreach ([false, true] as $selected) {
            $component = Livewire::test(ListSystemUsers::class);
            if ($selected) {
                $component->set('selectedTableRecords', [(string) $staff->getKey()])->callAction('download_excel');
            } else {
                $component->searchTable('010999100')->filterTable('is_active', '1')->callAction('download_excel');
            }
            $component->assertFileDownloaded();
            $path = tempnam(sys_get_temp_dir(), 'system-user-export-test-');
            try {
                file_put_contents($path, base64_decode(data_get($component->effects, 'download.content'), true));
                $rows = app(SpreadsheetRowReader::class)->read(new UploadedFile($path, 'users.xlsx', null, null, true));
                $this->assertCount(2, $rows);
                $this->assertSame('010999100', $rows[2][5]);
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_header_export_without_selection_exports_all_pages(): void
    {
        $rows = [];
        for ($index = 0; $index < 12; $index++) {
            $rows[] = $this->row(email: 'group-'.$index.'@example.test', phone: sprintf('010999%03d', $index));
        }
        app(SystemUserSpreadsheetService::class)->import($this->csv($rows));
        $page = Livewire::test(ListSystemUsers::class)->set('tableRecordsPerPage', 10)->call('gotoPage', 2);
        $this->assertTrue($page->instance()->getTable()->isSelectionEnabled());
        $this->assertSame([], $page->instance()->getTable()->getFlatBulkActions());
        $page->callAction('download_excel');
        $export = $this->exportedRows($page);
        $this->assertCount(14, $export); // Header, 12 staff, and the current admin.
        $this->assertContains('group-0@example.test', array_column($export, 4));
        $this->assertContains('group-11@example.test', array_column($export, 4));
    }

    public function test_header_export_uses_browser_selection_and_select_all_exclusions_within_filters(): void
    {
        $inactive = $this->row(email: 'group-inactive@example.test', phone: '010999103');
        $inactive[8] = '0';
        app(SystemUserSpreadsheetService::class)->import($this->csv([
            $this->row(email: 'group-first@example.test'),
            $this->row(email: 'group-second@example.test', phone: '010999102'),
            $inactive,
        ]));
        $first = SystemUser::where('phone', '010999100')->sole();
        $second = SystemUser::where('phone', '010999102')->sole();
        $inactive = SystemUser::where('phone', '010999103')->sole();
        foreach ([
            ['selectedRecordKeys' => [(string) $first->id, (string) $inactive->id]],
            ['selectedRecordKeys' => [], 'isTrackingDeselectedRecords' => true, 'deselectedRecordKeys' => [(string) $second->id]],
        ] as $arguments) {
            $page = Livewire::test(ListSystemUsers::class)->searchTable('group-')->filterTable('is_active', '1')
                ->callAction('download_excel', arguments: $arguments);
            $export = $this->exportedRows($page);
            $this->assertCount(2, $export);
            $this->assertSame('group-first@example.test', $export[2][4]);
        }
        $page = Livewire::test(ListSystemUsers::class)->searchTable('group-')->filterTable('is_active', '1')
            ->callAction('download_excel', arguments: ['selectedRecordKeys' => []]);
        $this->assertCount(3, $this->exportedRows($page));
    }

    public function test_invalid_selected_keys_do_not_fall_back_to_exporting_every_account(): void
    {
        $page = Livewire::test(ListSystemUsers::class)->callAction('download_excel', arguments: [
            'selectedRecordKeys' => ['invalid', -1, 0, '999999999'],
        ]);
        $this->assertCount(1, $this->exportedRows($page));
    }

    public function test_direct_selection_export_is_blocked_without_download_permission(): void
    {
        $viewer = $this->actor('export-viewer');
        $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:SystemUser', 'web'));
        $this->actingAs($viewer);
        $page = Livewire::test(ListSystemUsers::class);
        $this->assertFalse($page->instance()->getTable()->isSelectionEnabled());
        $page->call('downloadExcelFromTableSelection')->assertForbidden()->assertNoFileDownloaded();
    }

    public function test_individual_and_bulk_account_status_actions_are_removed(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([
            $this->row(), $this->row(email: 'otheradmin@example.test', phone: '010999101', role: 'admin'),
        ]));
        $page = Livewire::test(ListSystemUsers::class);
        foreach (['activate_account', 'deactivate_account'] as $action) {
            $page->assertTableBulkActionDoesNotExist($action);
            foreach (SystemUser::all() as $record) {
                $page->assertTableActionDoesNotExist($action, record: $record);
            }
        }
    }

    public function test_login_updates_the_linked_system_user_last_login(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row()]));
        $staff = SystemUser::where('phone', '010999100')->sole();
        $this->assertNull($staff->last_login_at);
        Event::dispatch(new Login('web', $staff->findLinkedLoginUser(), false));
        $this->assertNotNull($staff->fresh()->last_login_at);
    }

    public function test_other_admin_accounts_can_still_be_edited(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row(role: 'admin')]));
        $admin = SystemUser::where('phone', '010999100')->sole();
        Livewire::test(ListSystemUsers::class)->assertTableActionVisible('edit', $admin);

        Livewire::test(EditSystemUser::class, ['record' => $admin->getRouteKey()])
            ->fillForm(['first_name_latin' => 'UPDATED'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('UPDATED', $admin->fresh()->first_name_latin);
        $this->assertSame('UPDATED DARA', $admin->findLinkedLoginUser()->name_latin);
    }

    public function test_main_admin_edit_is_still_blocked(): void
    {
        app(SystemUserSpreadsheetService::class)->import($this->csv([$this->row(email: 'admin@gmail.com', role: 'admin')]));
        $primary = SystemUser::where('phone', '010999100')->sole();
        Livewire::test(ListSystemUsers::class)->assertTableActionHidden('edit', $primary);
        Livewire::test(EditSystemUser::class, ['record' => $primary->getRouteKey()])->assertForbidden();
    }

    public function test_removed_status_permissions_and_grants_are_retired_without_affecting_other_permissions(): void
    {
        $role = Role::findOrCreate('legacy-status-manager', 'web');
        foreach (['ActivateAccount:SystemUser', 'DeactivateAccount:SystemUser', 'Update:SystemUser', 'ActivateAccount:NewStudentAccount'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        FilamentActionPermissions::sync();
        FilamentActionPermissions::sync();
        foreach (['ActivateAccount:SystemUser', 'DeactivateAccount:SystemUser'] as $name) {
            $this->assertDatabaseMissing('permissions', ['name' => $name, 'guard_name' => 'web']);
            $this->assertNotContains($name, FilamentActionPermissions::all());
        }
        $this->assertEqualsCanonicalizing(['Update:SystemUser', 'ActivateAccount:NewStudentAccount'], $role->fresh()->permissions->pluck('name')->all());
    }

    public function test_editing_your_own_account_cannot_deactivate_your_login(): void
    {
        Livewire::test(ListSystemUsers::class);
        $self = SystemUser::where('username', 'manager')->sole();
        Livewire::test(EditSystemUser::class, ['record' => $self->getRouteKey()])
            ->assertFormFieldIsDisabled('is_active')
            ->fillForm(['phone' => '010999200', 'first_name_latin' => 'MANAGER', 'is_active' => false])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('MANAGER', $self->fresh()->first_name_latin);
        $this->assertTrue($self->fresh()->is_active);
        $this->assertTrue($self->findLinkedLoginUser()->is_active);
    }

    private function exportedRows($component): array
    {
        $component->assertFileDownloaded();
        $path = tempnam(sys_get_temp_dir(), 'system-user-selection-export-');
        try {
            file_put_contents($path, base64_decode(data_get($component->effects, 'download.content'), true));

            return app(SpreadsheetRowReader::class)->read(new UploadedFile($path, 'users.xlsx', null, null, true));
        } finally {
            @unlink($path);
        }
    }

    private function actor(string $username): User
    {
        return User::create([
            'registration_type' => 'admin', 'name' => $username, 'username' => $username,
            'email' => $username.'@example.test', 'password' => 'OriginalPassword123!',
            'date_of_birth' => '2000-01-01', 'is_active' => true,
        ]);
    }

    private function row(string $email = 'staff@example.test', string $phone = '010999100', string $role = 'registrar'): array
    {
        return ['សុខ', 'ដារា', 'sok', 'dara', $email, $phone, $role, 'StaffPassword123!', '1'];
    }

    private function csv(array $rows): UploadedFile
    {
        $handle = fopen('php://temp', 'r+');
        foreach ([self::HEADERS, ...$rows] as $row) {
            fputcsv($handle, $row, escape: '');
        }
        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return UploadedFile::fake()->createWithContent('users.csv', $contents);
    }
}
