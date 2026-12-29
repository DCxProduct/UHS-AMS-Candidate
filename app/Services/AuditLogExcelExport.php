<?php

namespace App\Services;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Models\AuditLog;
use App\Support\AuditLogger;
use App\Support\AuditValueChanges;
use App\Support\FilamentActionPermissions;
use App\Support\LocalizedDate;
use App\Support\OfficialReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

class AuditLogExcelExport
{
    private const WIDTHS = [1 => 30, 2 => 26, 3 => 26, 4 => 28, 5 => 16, 6 => 26, 7 => 80, 8 => 42];

    public function download(Builder $query, array $filters = [], ?string $search = null): BinaryFileResponse
    {
        abort_unless(AuditLogResource::canViewAny(), 403);
        FilamentActionPermissions::abortUnlessCanForResource(AuditLogResource::class, 'download_excel');
        abort_unless($query->getModel() instanceof AuditLog, 422);
        $query = (clone $query)->whereNotIn('audit_logs.action', ['login', 'logout']);
        if (Schema::hasColumn('audit_logs', 'records_cleared_at')) {
            $query->whereNull('audit_logs.records_cleared_at');
        }

        $lastId = (clone $query)->reorder()->max('audit_logs.id') ?? 0;
        $query->where('audit_logs.id', '<=', $lastId);
        if ((clone $query)->count() > 1048575) {
            throw ValidationException::withMessages(['export' => __('audit_logs.messages.excel_row_limit')]);
        }
        $headers = array_map(fn (string $key): string => __('audit_logs.fields.'.$key), [
            'created_at', 'actor', 'role', 'module', 'record', 'action', 'changes', 'ip_address',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'audit-excel-');
        $sheetPath = tempnam(sys_get_temp_dir(), 'audit-sheet-');
        if ($path === false || $sheetPath === false) {
            if (is_string($path)) {
                @unlink($path);
            }
            if (is_string($sheetPath)) {
                @unlink($sheetPath);
            }
            throw new RuntimeException('Could not create the audit workbook.');
        }

        try {
            // Reuse the application's workbook package and fonts. Stream audit rows to disk.
            OfficialReport::writeXlsx($path, [['name' => 'Audit Logs', 'rows' => [$headers]]]);
            $count = $this->writeWorksheet($query, $sheetPath, $headers);
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new RuntimeException('Could not open the audit workbook.');
            }
            try {
                if (! $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml')) {
                    throw new RuntimeException('Could not populate the audit workbook.');
                }
            } finally {
                if (! $zip->close()) {
                    throw new RuntimeException('Could not save the audit workbook.');
                }
            }
            clearstatcache(true, $path);
            $response = OfficialReport::excelDownload($path, 'កំណត់ហេតុសកម្មភាព', 'audit-logs');
            $response->headers->set('Cache-Control', 'no-store, private');

            AuditLogger::log(
                action: 'downloaded',
                description: 'Exported audit logs to Excel ('.$count.' records)',
                metadata: ['module' => 'Audit Logs', 'format' => 'xlsx', 'count' => $count, 'filters' => $filters, 'search' => $search],
            );

            return $response;
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        } finally {
            @unlink($sheetPath);
        }
    }

    private function writeWorksheet(Builder $query, string $path, array $headers): int
    {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not write the audit worksheet.');
        }
        try {
            $this->write($stream, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                .'<selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="28"/><cols>');
            foreach (self::WIDTHS as $column => $width) {
                $this->write($stream, '<col min="'.$column.'" max="'.$column.'" width="'.$width.'" customWidth="1"/>');
            }
            $this->write($stream, '</cols><sheetData>');
            $this->writeRow($stream, 1, $headers, true);
            $row = 1;
            foreach ($query->orderBy('audit_logs.id')->cursor() as $record) {
                if (++$row > 1048576) {
                    throw ValidationException::withMessages(['export' => __('audit_logs.messages.excel_row_limit')]);
                }
                $this->writeRow($stream, $row, [
                    LocalizedDate::auditDateTime($record->created_at, 'd-M-Y g:i A'),
                    $record->actor_name ?: __('audit_logs.values.system'), $record->actor_role, $record->module,
                    $record->metadata['target_id'] ?? '—', $record->action,
                    implode("\n", AuditValueChanges::forRecord($record)) ?: '—', $record->ip_address ?: '—',
                ]);
            }
            $this->write($stream, '</sheetData><autoFilter ref="A1:H'.$row.'"/></worksheet>');

            return $row - 1;
        } finally {
            fclose($stream);
        }
    }

    private function writeRow($stream, int $row, array $values, bool $header = false): void
    {
        $cells = [];
        $lines = 1;
        foreach (array_values($values) as $index => $value) {
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', (string) ($value ?? '')) ?? '';
            if (strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2 > 32767) {
                throw ValidationException::withMessages(['export' => __('audit_logs.messages.excel_cell_limit')]);
            }
            $wrappedLines = 0;
            foreach (explode("\n", $value) as $line) {
                $wrappedLines += max(1, (int) ceil(mb_strwidth($line, 'UTF-8') / (self::WIDTHS[$index + 1] - 2)));
            }
            $lines = max($lines, $wrappedLines);
            // Literal string cells preserve dates/IDs and prevent formula execution.
            $cells[] = '<c r="'.OfficialReport::columnName($index + 1).$row.'" s="'.($header ? 4 : 12).'" t="inlineStr">'
                .'<is><t xml:space="preserve">'.OfficialReport::xmlValue($value).'</t></is></c>';
        }
        $height = $header ? 34 : min(409, max(28, $lines * 22 + 6));
        $this->write($stream, '<row r="'.$row.'" ht="'.$height.'" customHeight="1">'.implode('', $cells).'</row>');
    }

    private function write($stream, string $text): void
    {
        $length = strlen($text);
        $written = 0;
        while ($written < $length) {
            $result = fwrite($stream, substr($text, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Could not write the audit workbook.');
            }
            $written += $result;
        }
    }
}
