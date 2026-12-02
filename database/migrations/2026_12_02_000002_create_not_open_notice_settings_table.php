<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('not_open_notice_settings', function (Blueprint $table): void {
            $table->id();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        // Start with the most recently edited enabled notice, keeping old form settings intact.
        $notices = DB::table('custom_forms')->whereNull('deleted_at')->where('is_active', true)
            ->where('slug', '!=', 'profile')->whereNotNull('not_open_notice')
            ->orderByDesc('updated_at')->orderByDesc('id')->pluck('not_open_notice')
            ->map(fn ($value): array => is_array($value) ? $value : (json_decode($value, true) ?: []))
            ->filter(fn (array $settings): bool => $settings !== []);
        $settings = $notices->first(fn (array $settings): bool => (bool) ($settings['is_active'] ?? false))
            ?? $notices->first() ?? [];

        DB::table('not_open_notice_settings')->insert([
            'id' => 1, 'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('not_open_notice_settings');
    }
};
