<?php

namespace App\Filament\Admin\Resources\CandidateEntranceStatistics;

use App\Filament\Admin\Resources\CandidateEntranceStatistics\Tables\CandidateEntranceStatisticsTable;
use App\Filament\Concerns\AdminOnly;
use App\Models\CandidateEntranceStatistic;
use App\Support\EntranceStatisticsQuery;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CandidateEntranceStatisticResource extends Resource
{
    use AdminOnly;

    public const HIDDEN_FLAG = 'hidden_from_review_applications';

    protected static ?string $model = CandidateEntranceStatistic::class;

    protected static ?string $slug = 'entrance-exam-statistics';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('navigation.candidate_entrance_statistics');
    }

    public static function getNavigationBadge(): ?string
    {
        return number_format(
            static::getEloquentQuery()
                ->where(function (Builder $query): void {
                    $query
                        ->whereNull('data->candidate_status')
                        ->orWhere('data->candidate_status', '')
                        ->orWhere('data->candidate_status', 'pending');
                })
                ->count(),
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.groups.candidates');
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    public static function getModelLabel(): string
    {
        return __('candidate_entrance_statistics.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('candidate_entrance_statistics.plural_model_label');
    }

    public static function getEloquentQuery(): Builder
    {
        return EntranceStatisticsQuery::apply(parent::getEloquentQuery());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return CandidateEntranceStatisticsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCandidateEntranceStatistics::route('/'),
        ];
    }
}
