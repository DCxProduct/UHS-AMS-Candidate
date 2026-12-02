<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_forms', function (Blueprint $table): void {
            $table->json('not_open_notice')->nullable();
        });

        // Retire the extra status if it was selected before notice settings were added.
        DB::table('closing_dates')->where('status', 'not_open_yet')->update(['status' => 'not_open']);
    }

    public function down(): void
    {
        Schema::table('custom_forms', function (Blueprint $table): void {
            $table->dropColumn('not_open_notice');
        });
    }
};
