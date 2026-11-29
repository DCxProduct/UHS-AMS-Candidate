<?php

use App\Support\MenuRecordVisibility;
use App\Support\PassedResultQuery;
use App\Support\PassedResultStorage;
use App\Support\WorkflowPassedResultRouting;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private bool $excludeCleared = false;

    private const COLUMNS = [
        'id', 'custom_form_id', 'created_by', 'reviewed_by', 'review_status', 'review_note', 'reviewed_at',
        'candidate_id', 'candidate_id_year', 'data', 'workflow_snapshot', 'submission_next_steps_snapshot',
        'passed_entrance_deleted_at', 'passed_exit_deleted_at', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        foreach (PassedResultStorage::TABLES as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                // Preserve application IDs used by workflow history, payments, and AMS.
                $table->unsignedBigInteger('id')->primary();
                $table->foreign('id')->references('id')->on('custom_form_entries')->cascadeOnDelete();
                $table->unsignedBigInteger('custom_form_id')->index();
                $table->unsignedBigInteger('created_by')->nullable()->index();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->string('review_status')->default('pending')->index();
                $table->text('review_note')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('candidate_id', 100)->nullable()->index();
                $table->unsignedSmallInteger('candidate_id_year')->nullable();
                $table->json('data')->nullable();
                $table->json('workflow_snapshot')->nullable();
                $table->json('submission_next_steps_snapshot')->nullable();
                $table->timestamp('passed_entrance_deleted_at')->nullable()->index();
                $table->timestamp('passed_exit_deleted_at')->nullable()->index();
                $table->timestamps();
            });
        }

        // Database triggers cover Eloquent, quiet saves, raw workflow updates, and imports.
        // Result pages query the dedicated tables and never rebuild storage during reads.
        $this->rebuildTriggers();

        foreach (PassedResultStorage::TABLES as $menu => $table) {
            DB::unprepared($this->synchronizeSql($menu, $table, '1 = 1'));
        }
    }

    public function down(): void
    {
        $this->dropTriggers();

        // Original applications, workflow snapshots, and menu visibility are retained.
        foreach (array_reverse(PassedResultStorage::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function rebuildTriggers(bool $excludeCleared = false): void
    {
        $this->excludeCleared = $excludeCleared;
        $this->dropTriggers();
        $this->installTrigger('custom_form_entries', 'insert', 'custom_form_entries.id = NEW.id');
        $this->installTrigger('custom_form_entries', 'update', 'custom_form_entries.id = NEW.id');
        $this->installTrigger('custom_forms', 'update', 'custom_form_entries.custom_form_id = NEW.id');
    }

    private function dropTriggers(): void
    {
        foreach (['custom_form_entries' => ['insert', 'update'], 'custom_forms' => ['update']] as $table => $events) {
            foreach ($events as $event) {
                $name = $table.'_results_'.$event;
                if (DB::getDriverName() === 'pgsql') {
                    DB::unprepared("DROP TRIGGER IF EXISTS {$name} ON {$table}; DROP FUNCTION IF EXISTS {$name}();");
                } else {
                    DB::statement("DROP TRIGGER IF EXISTS {$name}");
                }
            }
        }

    }

    private function installTrigger(string $table, string $event, string $scope): void
    {
        $name = $table.'_results_'.$event;
        $body = '';
        foreach (PassedResultStorage::TABLES as $menu => $resultTable) {
            $body .= $this->synchronizeSql($menu, $resultTable, $scope)."\n";
        }
        $event = strtoupper($event);
        if ($table === 'custom_forms' && in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            $event .= ' OF passed_result_menu, is_active, slug, deleted_at';
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger AS $$ BEGIN {$body} RETURN NEW; END; $$ LANGUAGE plpgsql;");
            DB::unprepared("CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}();");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW BEGIN {$body} END;");
        }
    }

    private function synchronizeSql(string $menu, string $table, string $scope): string
    {
        $grammar = DB::connection()->getQueryGrammar();
        $columns = implode(', ', array_map(fn (string $column): string => $grammar->wrap($column), self::COLUMNS));
        $eligible = $this->sql(PassedResultQuery::apply(CustomFormEntry::query(), $menu)
            ->whereRaw($scope)->select('custom_form_entries.id'));
        $routingQuery = WorkflowPassedResultRouting::apply(CustomFormEntry::query(), $menu)
            ->whereRaw($scope)->select('custom_form_entries.id');
        if ($this->excludeCleared) {
            MenuRecordVisibility::visible($routingQuery, 'hidden_from_'.$menu);
        }
        $routing = $this->sql($routingQuery);

        // Keep a released result's latest state even when a gate is reopened. The
        // normal eligibility filter hides it until the workflow releases it again.
        $source = $this->sql(DB::table('custom_form_entries')
            ->select(array_map(fn (string $column): string => 'custom_form_entries.'.$column, self::COLUMNS))
            ->leftJoin($table.' as stored_result', 'stored_result.id', '=', 'custom_form_entries.id')
            ->whereRaw($scope)
            ->whereRaw("custom_form_entries.id IN ({$routing})")
            ->whereRaw("(custom_form_entries.id IN ({$eligible}) OR stored_result.id IS NOT NULL)"));

        $updates = implode(', ', array_map(function (string $column) use ($grammar): string {
            $wrapped = $grammar->wrap($column);

            return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
                ? "{$wrapped} = VALUES({$wrapped})"
                : "{$wrapped} = excluded.{$wrapped}";
        }, array_diff(self::COLUMNS, ['id'])));
        $upsert = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? "ON DUPLICATE KEY UPDATE {$updates}"
            : "ON CONFLICT (id) DO UPDATE SET {$updates}";

        return "DELETE FROM {$table} WHERE id IN (SELECT id FROM custom_form_entries WHERE {$scope}) AND id NOT IN ({$routing});\n"
            ."INSERT INTO {$table} ({$columns}) {$source} {$upsert};";
    }

    private function sql(Builder|EloquentBuilder $query): string
    {
        if (DB::getDriverName() !== 'pgsql') {
            return $query->toRawSql();
        }

        // PostgreSQL's JSON ->> operator returns text. Quoted numeric literals
        // retain prepared-query type inference instead of comparing text to int.
        $bindings = array_map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value, $query->getBindings());

        return DB::connection()->getQueryGrammar()->substituteBindingsIntoRawSql($query->toSql(), $bindings);
    }
};
