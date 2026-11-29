<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('audit_logs', 'records_cleared_at')) {
            return;
        }

        DB::table('audit_logs')->whereNotNull('records_cleared_at')->delete();
    }

    public function down(): void
    {
        // Permanently deleted audit history cannot be restored.
    }
};
