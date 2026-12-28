<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLogBackupOperation extends Model
{
    protected $fillable = ['backup_id', 'type', 'status', 'size_bytes', 'record_count'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'record_count' => 'integer',
        ];
    }

    public function canBeRestored(): bool
    {
        return $this->type === 'backup' && $this->status === 'completed';
    }
}
