<?php

namespace App\Services;

use App\Models\AuditLogBackupOperation;
use App\Support\AuditLogger;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AuditLogBackupService
{
    public function backup(): AuditLogBackupOperation
    {
        return $this->recordOperation('backup', null, function (AuditLogBackupOperation $operation): void {
            $size = 0;
            $count = 0;

            // One read gives a consistent view while the payload is encrypted and stored in batches.
            foreach (DB::table('audit_logs')->orderBy('id')->cursor()->chunk(50) as $batch) {
                $rows = $batch->values()->all();
                $payload = Crypt::encryptString(json_encode($rows, JSON_THROW_ON_ERROR));

                DB::table('audit_log_backup_chunks')->insert([
                    'backup_id' => $operation->id,
                    'payload' => $payload,
                ]);

                $size += strlen($payload);
                $count += count($rows);
            }

            $operation->fill(['size_bytes' => $size, 'record_count' => $count]);
        });
    }

    public function restore(AuditLogBackupOperation $backup): AuditLogBackupOperation
    {
        return $this->recordOperation('restore', $backup, function (AuditLogBackupOperation $operation, AuditLogBackupOperation $source): void {
            $logs = DB::table('audit_logs');
            $size = 0;
            $count = 0;
            $restored = 0;

            foreach (DB::table('audit_log_backup_chunks')->where('backup_id', $source->id)->lazyById(10) as $chunk) {
                $rows = json_decode(Crypt::decryptString($chunk->payload), true, flags: JSON_THROW_ON_ERROR);
                $size += strlen($chunk->payload);
                $count += count($rows);

                $existing = (clone $logs)->whereIn('id', array_column($rows, 'id'))->pluck('id')->flip();
                $missing = array_filter($rows, fn (array $row): bool => ! $existing->has($row['id']));
                $logs->insert(array_values($missing));
                $restored += count($missing);
            }

            if ($size !== $source->size_bytes || $count !== $source->record_count) {
                throw new RuntimeException('The audit log backup is incomplete.');
            }

            $operation->fill(['size_bytes' => $size, 'record_count' => $restored]);
        });
    }

    private function recordOperation(string $type, ?AuditLogBackupOperation $backup, Closure $perform): AuditLogBackupOperation
    {
        $attributes = ['type' => $type, 'backup_id' => $backup?->id];

        try {
            return DB::transaction(function () use ($attributes, $perform, $type, $backup): AuditLogBackupOperation {
                if ($backup) {
                    $backup = AuditLogBackupOperation::query()->lockForUpdate()->findOrFail($backup->id);
                    if (! $backup->canBeRestored()) {
                        throw new RuntimeException('The source is not a completed audit log backup.');
                    }
                }

                $operation = AuditLogBackupOperation::query()->create($attributes + ['status' => 'completed']);
                $perform($operation, $backup);
                $operation->save();

                AuditLogger::log(
                    action: $type === 'backup' ? 'backed_up' : 'restored',
                    metadata: [
                        'module' => 'Audit Logs',
                        'backup_id' => $backup?->id ?? $operation->id,
                        'operation_id' => $operation->id,
                        'count' => $operation->record_count,
                    ],
                );

                return $operation;
            });
        } catch (Throwable $exception) {
            // Database exceptions can include audit records in their SQL bindings.
            Log::warning('Audit log backup or restore failed.', [
                ...$attributes,
                'exception_type' => $exception::class,
            ]);

            return AuditLogBackupOperation::query()->create($attributes + [
                'status' => 'failed',
                'size_bytes' => $backup?->size_bytes,
            ]);
        }
    }
}
