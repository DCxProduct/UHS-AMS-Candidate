<?php

use App\Support\MenuRecordVisibility;
use App\Support\StatisticsMenuOptions;
use App\Support\WorkflowStatisticsRouting;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private bool $excludeCleared = false;

    private const TABLE = 'candidate_entrance_statistics';

    private const COLUMNS = [
        'id', 'custom_form_id', 'created_by', 'reviewed_by', 'review_status', 'review_note', 'reviewed_at',
        'candidate_id', 'candidate_id_year', 'data', 'workflow_snapshot', 'submission_next_steps_snapshot',
        'form_entries_deleted_at', 'payment_status_lists_deleted_at', 'entrance_statistics_deleted_at',
        'passed_entrance_deleted_at', 'passed_exit_deleted_at', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table): void {
            // The application ID continues to identify workflow, payment, and notification history.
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
            $table->timestamp('form_entries_deleted_at')->nullable();
            $table->timestamp('payment_status_lists_deleted_at')->nullable();
            $table->timestamp('entrance_statistics_deleted_at')->nullable()->index();
            $table->timestamp('passed_entrance_deleted_at')->nullable();
            $table->timestamp('passed_exit_deleted_at')->nullable();
            $table->timestamps();
        });

        $this->rebuildTriggers();
        DB::unprepared($this->synchronizeSql('1 = 1'));
    }

    public function down(): void
    {
        $this->dropTriggers();
        Schema::dropIfExists(self::TABLE);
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
                $name = $table.'_entrance_statistics_'.$event;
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
        $name = $table.'_entrance_statistics_'.$event;
        $body = $this->synchronizeSql($scope);
        $event = strtoupper($event);
        if ($table === 'custom_forms' && in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            $event .= ' OF statistics_menu, slug, deleted_at';
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger AS $$ BEGIN {$body} RETURN NEW; END; $$ LANGUAGE plpgsql;");
            DB::unprepared("CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}();");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} AFTER {$event} ON {$table} FOR EACH ROW BEGIN {$body} END;");
        }
    }

    private function synchronizeSql(string $scope): string
    {
        $table = self::TABLE;
        $grammar = DB::connection()->getQueryGrammar();
        $columns = implode(', ', array_map(fn (string $column): string => $grammar->wrap($column), self::COLUMNS));
        $routingQuery = WorkflowStatisticsRouting::apply(CustomFormEntry::query(), StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS)
            ->whereRaw($scope)
            ->whereHas('customForm', fn (Builder $form): Builder => $form->where('slug', '!=', 'profile'))
            ->select('custom_form_entries.id');
        if ($this->excludeCleared) {
            MenuRecordVisibility::visible($routingQuery, 'hidden_from_review_applications');
        }
        $routing = $this->sql($routingQuery);

        // Keep routed candidates before and after payment; the existing eligibility
        // query reads current receipts and workflow gates when displaying the list.
        $source = DB::table('custom_form_entries')
            ->select(array_map(fn (string $column): string => 'custom_form_entries.'.$column, self::COLUMNS))
            ->whereRaw($scope)->whereRaw("custom_form_entries.id IN ({$routing})")->toRawSql();
        $updates = implode(', ', array_map(function (string $column) use ($grammar): string {
            $column = $grammar->wrap($column);

            return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
                ? "{$column} = VALUES({$column})"
                : "{$column} = excluded.{$column}";
        }, array_diff(self::COLUMNS, ['id'])));
        $upsert = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? "ON DUPLICATE KEY UPDATE {$updates}"
            : "ON CONFLICT (id) DO UPDATE SET {$updates}";

        return "DELETE FROM {$table} WHERE id IN (SELECT id FROM custom_form_entries WHERE {$scope}) AND id NOT IN ({$routing});\n"
            ."INSERT INTO {$table} ({$columns}) {$source} {$upsert};";
    }

    private function sql(Builder|QueryBuilder $query): string
    {
        if (DB::getDriverName() !== 'pgsql') {
            return $query->toRawSql();
        }
        // Quoted numeric JSON-text comparisons retain prepared-query type inference.
        $bindings = array_map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value, $query->getBindings());

        return DB::connection()->getQueryGrammar()->substituteBindingsIntoRawSql($query->toSql(), $bindings);
    }
};
