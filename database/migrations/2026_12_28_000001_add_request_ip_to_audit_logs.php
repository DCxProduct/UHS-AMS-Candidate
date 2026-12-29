<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_logs') && ! Schema::hasColumn('audit_logs', 'ip_address')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                // Historical rows stay null; request IPs cannot be reconstructed.
                $table->string('ip_address', 45)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('audit_logs', 'ip_address')) {
            Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('ip_address'));
        }
    }
};
