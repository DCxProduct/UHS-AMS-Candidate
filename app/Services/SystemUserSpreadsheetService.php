<?php

namespace App\Services;

use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\AccountUser;
use App\Models\SystemUser;
use App\Support\AuditLogger;
use App\Support\FilamentActionPermissions;
use App\Support\LocalizedDate;
use App\Support\OfficialReport;
use App\Support\SpreadsheetRowReader;
use App\Support\SystemUsername;
use App\Support\UserTypeOptions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class SystemUserSpreadsheetService
{
    private const HEADERS = ['first_name_kh', 'last_name_kh', 'first_name_latin', 'last_name_latin', 'email', 'phone', 'role', 'password', 'is_active'];

    public function download(iterable $records = [], bool $template = false): BinaryFileResponse
    {
        $this->authorize($template ? 'import_excel' : 'download_excel');
        $rows = [self::HEADERS];
        if (! $template) {
            $rows[0][] = 'last_login_at';
            foreach ($records as $record) {
                $rows[] = [
                    $record->first_name_kh, $record->last_name_kh,
                    $record->first_name_latin, $record->last_name_latin,
                    $record->email, $record->phone,
                    implode(', ', $record->roles ?? []), '',
                    $record->is_active ? '1' : '0',
                    $record->last_login_at ? LocalizedDate::auditDateTime($record->last_login_at, 'd-M-Y g:i A') : '',
                ];
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'system-users-');
        if ($path === false) {
            throw new \RuntimeException('Could not create the system users spreadsheet.');
        }

        $roleRows = [
            ['role', __('system_users.fields.candidate_type')],
            ...collect(UserTypeOptions::systemOptions())->map(fn (string $label, string $key): array => [$key, $label])->values()->all(),
        ];

        try {
            OfficialReport::writeXlsx($path, [
                ['name' => 'System Users', 'rows' => $rows,
                    'options' => $this->worksheetOptions($rows, array_slice([1 => 26, 2 => 26, 3 => 26, 4 => 26, 5 => 40, 6 => 22, 7 => 32, 8 => 22, 9 => 18, 10 => 30], 0, count($rows[0]), true))],
                ['name' => 'Roles', 'rows' => $roleRows,
                    'options' => $this->worksheetOptions($roleRows, [1 => 35, 2 => 50])],
                ['name' => 'Instructions', 'rows' => [[__('system_users.import.help')]],
                    'options' => ['columnWidths' => [1 => 100], 'defaultRowStyle' => 12, 'rowHeights' => [1 => 88]]],
            ]);

            AuditLogger::log(
                action: 'downloaded',
                description: $template ? 'Downloaded system user import template' : 'Exported system users to Excel',
                metadata: ['module' => 'System Users', 'format' => 'xlsx', 'template' => $template, 'count' => count($rows) - 1],
            );

            return $template
                ? response()->download($path, 'system-users-template.xlsx', [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ])->deleteFileAfterSend(true)
                : OfficialReport::excelDownload($path, 'អ្នកប្រើប្រាស់ប្រព័ន្ធ', 'system-users');
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        }
    }

    private function worksheetOptions(array $rows, array $widths): array
    {
        $heights = [1 => 34];
        foreach (array_slice($rows, 1, null, true) as $index => $row) {
            $lines = 1;
            foreach (array_values($row) as $column => $value) {
                $wrappedLines = 0;
                foreach (explode("\n", (string) ($value ?? '')) as $line) {
                    $wrappedLines += max(1, (int) ceil(mb_strwidth($line, 'UTF-8') / ($widths[$column + 1] - 2)));
                }
                $lines = max($lines, $wrappedLines);
            }
            $heights[$index + 1] = min(409, max(28, $lines * 22 + 6));
        }

        return [
            'columnWidths' => $widths,
            'rowStyles' => [1 => 4],
            'defaultRowStyle' => 12,
            'rowHeights' => $heights,
            'freezeRows' => 1,
            'autoFilter' => 'A1:'.OfficialReport::columnName(count($rows[0])).count($rows),
        ];
    }

    public function import(UploadedFile $file): int
    {
        $this->authorize('import_excel');
        abort_unless(SystemUserResource::canCreate(), 403);

        $rows = app(SpreadsheetRowReader::class)->read($file);
        $firstRow = array_key_first($rows);
        $headers = $rows[$firstRow] ?? [];
        unset($rows[$firstRow]);
        if (array_diff(self::HEADERS, $headers) !== [] || count($headers) !== count(array_unique($headers))) {
            $this->fail(__('system_users.import.headers'));
        }
        if ($rows === []) {
            $this->fail(__('system_users.import.empty'));
        }

        $roles = array_keys(UserTypeOptions::systemOptions());

        return DB::transaction(function () use ($rows, $headers, $roles): int {
            foreach ($rows as $number => $row) {
                $data = [];
                foreach ($headers as $column => $key) {
                    $data[$key] = trim((string) ($row[$column] ?? ''));
                }
                $data['email'] = $data['email'] === '' ? null : mb_strtolower($data['email']);
                $data['role'] = collect($roles)->first(fn (string $role): bool => strcasecmp($role, $data['role']) === 0) ?? $data['role'];
                $data['is_active'] = $data['is_active'] === '' ? '1' : $data['is_active'];
                $validator = Validator::make($data, [
                    'first_name_kh' => ['nullable', 'string', 'max:75'],
                    'last_name_kh' => ['nullable', 'string', 'max:75'],
                    'first_name_latin' => ['nullable', 'string', 'max:75'],
                    'last_name_latin' => ['nullable', 'string', 'max:75'],
                    'email' => ['nullable', 'email', 'max:150'],
                    'phone' => ['required', 'regex:/^[0-9]{9,10}$/'],
                    'role' => ['required', Rule::in($roles)],
                    'password' => ['required', 'string', 'min:8', 'max:255'],
                    'is_active' => ['required', Rule::in(['0', '1'])],
                ]);
                if ($validator->fails()) {
                    // Never include spreadsheet values (especially passwords) in errors.
                    $this->fail(__('system_users.import.row_error', ['row' => $number, 'message' => $validator->errors()->first()]));
                }

                foreach ([SystemUser::class, AccountUser::class] as $model) {
                    $duplicate = $model::withTrashed()->where(function ($query) use ($data): void {
                        $query->where('phone', $data['phone']);
                        if ($data['email'] !== null) {
                            $query->orWhereRaw('LOWER(email) = ?', [$data['email']]);
                        }
                    })->exists();
                    if ($duplicate) {
                        $this->fail(__('system_users.import.row_error', ['row' => $number, 'message' => __('system_users.import.duplicate')]));
                    }
                }

                $username = SystemUsername::generate($data['email'], $data['phone']);
                $systemUser = SystemUser::query()->create([
                    'name' => $username,
                    'username' => $username,
                    'first_name_kh' => $data['first_name_kh'] ?: null,
                    'last_name_kh' => $data['last_name_kh'] ?: null,
                    'first_name_latin' => mb_strtoupper($data['first_name_latin']) ?: null,
                    'last_name_latin' => mb_strtoupper($data['last_name_latin']) ?: null,
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'roles' => UserTypeOptions::assignableSystemRoles($data['role']),
                    'password' => $data['password'],
                    'is_active' => $data['is_active'] === '1',
                    'email_verified_at' => now(),
                ]);
                $systemUser->syncLoginUser();
            }

            AuditLogger::log(
                action: 'imported',
                description: 'Imported system users from Excel',
                metadata: ['module' => 'System Users', 'count' => count($rows)],
            );

            return count($rows);
        });
    }

    private function authorize(string $action): void
    {
        abort_unless(SystemUserResource::canAccess(), 403);
        FilamentActionPermissions::abortUnlessCanForResource(SystemUserResource::class, $action);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
