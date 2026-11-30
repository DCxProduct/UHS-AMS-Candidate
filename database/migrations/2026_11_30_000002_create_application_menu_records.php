<?php

use App\Support\ApplicationMenuRecordStorage;
use App\Support\MenuRecordVisibility;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TRIGGER = 'custom_form_entries_application_menu_insert';

    public function up(): void
    {
        $table = ApplicationMenuRecordStorage::TABLE;
        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->unsignedBigInteger('id')->primary();
            $blueprint->foreign('id')->references('id')->on('custom_form_entries')->cascadeOnDelete();
        });

        $query = $this->eligible()->whereRaw('custom_form_entries.id = NEW.id')->select('custom_form_entries.id')->toBase();
        $bindings = $query->getBindings();
        if (DB::getDriverName() === 'pgsql') {
            $bindings = array_map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value, $bindings);
        }
        $select = DB::connection()->getQueryGrammar()->substituteBindingsIntoRawSql($query->toSql(), $bindings);
        $insert = "INSERT INTO {$table} (id) {$select}";
        $name = self::TRIGGER;
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger AS $$ BEGIN {$insert} ON CONFLICT (id) DO NOTHING; RETURN NEW; END; $$ LANGUAGE plpgsql;");
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON custom_form_entries FOR EACH ROW EXECUTE FUNCTION {$name}();");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON custom_form_entries BEGIN {$insert} ON CONFLICT (id) DO NOTHING; END;");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON custom_form_entries FOR EACH ROW {$insert} ON DUPLICATE KEY UPDATE id = VALUES(id)");
        }

        DB::table($table)->insertOrIgnoreUsing(['id'], $this->eligible()->select('custom_form_entries.id')->toBase());
    }

    public function down(): void
    {
        $name = self::TRIGGER;
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name} ON custom_form_entries; DROP FUNCTION IF EXISTS {$name}();");
        } else {
            DB::statement("DROP TRIGGER IF EXISTS {$name}");
        }
        Schema::dropIfExists(ApplicationMenuRecordStorage::TABLE);
    }

    private function eligible()
    {
        return MenuRecordVisibility::visibleSource(CustomFormEntry::query(), 'hidden_from_form_entries');
    }
};
