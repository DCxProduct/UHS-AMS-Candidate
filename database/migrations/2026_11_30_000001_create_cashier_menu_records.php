<?php

use App\Support\CashierMenuRecordStorage;
use App\Support\MenuRecordVisibility;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (CashierMenuRecordStorage::TABLES as $source => $table) {
            Schema::create($table, function (Blueprint $blueprint) use ($source): void {
                $blueprint->unsignedBigInteger('id')->primary();
                $blueprint->foreign('id')->references('id')->on($source)->cascadeOnDelete();
            });

            $this->installTrigger($source, $table);
            DB::table($table)->insertOrIgnoreUsing(['id'], $this->eligible($source)->select($source.'.id'));
        }
    }

    public function down(): void
    {
        foreach (array_reverse(CashierMenuRecordStorage::TABLES, true) as $source => $table) {
            $name = $this->triggerName($source);
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$name} ON {$source}; DROP FUNCTION IF EXISTS {$name}();");
            } else {
                DB::statement("DROP TRIGGER IF EXISTS {$name}");
            }
            Schema::dropIfExists($table);
        }
    }

    private function eligible(string $source)
    {
        return $source === 'payments'
            ? DB::table($source)->whereNull('records_cleared_at')
            : MenuRecordVisibility::visible(CustomFormEntry::query(), 'hidden_from_payment_status_lists')->toBase();
    }

    private function installTrigger(string $source, string $table): void
    {
        $name = $this->triggerName($source);
        $query = $this->eligible($source)->whereRaw($source.'.id = NEW.id')->select($source.'.id');
        $bindings = $query->getBindings();
        if (DB::getDriverName() === 'pgsql') {
            $bindings = array_map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value, $bindings);
        }
        $select = DB::connection()->getQueryGrammar()->substituteBindingsIntoRawSql($query->toSql(), $bindings);
        $insert = "INSERT INTO {$table} (id) {$select}";
        // Insert-only triggers cover Eloquent and raw imports; source updates never recreate cleared list rows.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger AS $$ BEGIN {$insert} ON CONFLICT (id) DO NOTHING; RETURN NEW; END; $$ LANGUAGE plpgsql;");
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON {$source} FOR EACH ROW EXECUTE FUNCTION {$name}();");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON {$source} BEGIN {$insert} ON CONFLICT (id) DO NOTHING; END;");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} AFTER INSERT ON {$source} FOR EACH ROW {$insert} ON DUPLICATE KEY UPDATE id = VALUES(id)");
        }
    }

    private function triggerName(string $source): string
    {
        return $source.'_cashier_menu_insert';
    }
};
