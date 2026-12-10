<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class CandidateMaintenanceSetting extends Model
{
    protected $fillable = ['enabled', 'reopens_at', 'title', 'message', 'html_code'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'reopens_at' => 'immutable_datetime'];
    }

    public static function current(): ?self
    {
        // Deploying the code before its migration must keep the existing portal working.
        return Schema::hasTable('candidate_maintenance_settings') ? static::query()->find(1) : null;
    }

    public function isActive(): bool
    {
        return $this->enabled && ($this->reopens_at === null || $this->reopens_at->isFuture());
    }

    public function retryAfter(): int
    {
        return $this->reopens_at ? max(1, (int) ceil(now()->diffInSeconds($this->reopens_at, false))) : 60;
    }
}
