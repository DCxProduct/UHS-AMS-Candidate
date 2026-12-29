<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_log_backup_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_id')->nullable()->constrained('audit_log_backup_operations');
            $table->string('type', 10);
            $table->string('status', 10);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedBigInteger('record_count')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_log_backup_chunks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_id')->constrained('audit_log_backup_operations')->cascadeOnDelete();
            $table->longText('payload');
            $table->index(['backup_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log_backup_chunks');
        Schema::dropIfExists('audit_log_backup_operations');
    }
};
