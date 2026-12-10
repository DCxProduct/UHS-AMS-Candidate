<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('system_guide_books')) {
            return;
        }
        if (! Schema::hasColumn('system_guide_books', 'audience')) {
            Schema::table('system_guide_books', function (Blueprint $table): void {
                // Existing content stays with the System User guide, including its file and publication state.
                $table->string('audience', 20)->default('system')->index();
            });
        }
        if (DB::table('system_guide_books')->exists()
            && ! DB::table('system_guide_books')->where('audience', 'candidate')->exists()) {
            DB::table('system_guide_books')->insert([
                'id' => ((int) DB::table('system_guide_books')->max('id')) + 1,
                'audience' => 'candidate', 'title_en' => 'Candidate Guide',
                'title_km' => 'សៀវភៅណែនាំសម្រាប់បេក្ខជន',
                'description_en' => 'Guide to using the candidate system.',
                'description_km' => 'សេចក្ដីណែនាំអំពីការប្រើប្រាស់ប្រព័ន្ធបេក្ខជន។',
                'file_path' => '', 'file_name' => null, 'is_published' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if (DB::connection()->getDriverName() === 'pgsql' && DB::table('system_guide_books')->exists()) {
            DB::statement("SELECT setval(pg_get_serial_sequence('system_guide_books', 'id'), (SELECT MAX(id) FROM system_guide_books), true)");
        }
    }

    public function down(): void
    {
        // Keep audience assignments and files: merging them back would expose the wrong guide.
    }
};
