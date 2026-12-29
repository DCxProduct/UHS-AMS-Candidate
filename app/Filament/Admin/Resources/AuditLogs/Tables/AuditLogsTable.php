<?php

namespace App\Filament\Admin\Resources\AuditLogs\Tables;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Models\AuditLog;
use App\Support\AuditValueChanges;
use App\Support\CaseInsensitiveSearch;
use App\Support\LocalizedDate;
use App\Support\TableFilterOptions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;

class AuditLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('audit_logs.fields.created_at'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::auditDateTime($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, $query->getModel()->qualifyColumn('created_at'), $search)),

                TextColumn::make('actor_name')
                    ->label(__('audit_logs.fields.actor'))
                    ->placeholder(__('audit_logs.values.system'))
                    ->description(fn (AuditLog $record): ?string => filled($record->actor_role)
                        && strcasecmp(trim((string) $record->actor_name), trim($record->actor_role)) !== 0
                            ? __('audit_logs.fields.role').': '.$record->actor_role : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $query) use ($search): void {
                        CaseInsensitiveSearch::apply($query, 'actor_name', $search);
                        $query->orWhere(fn (Builder $query): Builder => CaseInsensitiveSearch::apply($query, 'actor_role', $search))
                            ->orWhere(fn (Builder $query): Builder => CaseInsensitiveSearch::apply($query, 'description', $search));
                        if (str_contains(CaseInsensitiveSearch::normalize(__('audit_logs.values.system')), CaseInsensitiveSearch::normalize($search))) {
                            $query->orWhere(fn (Builder $missing): Builder => $missing->whereNull('actor_name')->orWhere('actor_name', ''));
                        }
                    }))
                    ->wrap(),

                TextColumn::make('module')
                    ->label(__('audit_logs.fields.module'))
                    ->description(fn (AuditLog $record): ?string => filled($record->metadata['target_id'] ?? null)
                        ? __('audit_logs.fields.record').' #'.$record->metadata['target_id'] : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyMapped($query, 'module', $search, __('audit_logs.values.modules')))
                    ->formatStateUsing(fn (?string $state): string => self::translateModule($state)),

                TextColumn::make('action')
                    ->label(__('audit_logs.fields.action'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyMapped($query, 'action', $search, __('audit_logs.values.actions')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::translateAction($state))
                    ->color(fn (?string $state): string => match ($state) {
                        'created', 'copied', 'activated', 'approved' => 'success',
                        'updated', 'permissions_updated', 'reverted', 'deactivated' => 'warning',
                        'deleted', 'cleared', 'rejected' => 'danger',
                        default => 'info',
                    }),

                TextColumn::make('value_changes')
                    ->label(__('audit_logs.fields.changes'))
                    ->getStateUsing(fn (AuditLog $record): array => AuditValueChanges::forRecord($record))
                    ->listWithLineBreaks()
                    ->placeholder('—')
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 260px; max-width: 36rem; overflow-wrap: anywhere;']),

                TextColumn::make('ip_address')
                    ->label(__('audit_logs.fields.ip_address'))
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => Schema::hasColumn('audit_logs', 'ip_address')
                        ? CaseInsensitiveSearch::apply($query, 'ip_address', $search) : $query),
            ])
            ->filters([
                Filter::make('audit_log_filters')
                    ->label(new HtmlString('&nbsp;'))
                    ->schema([
                        Select::make('module')
                            ->label(__('audit_logs.fields.module'))
                            ->options(fn (HasTable $livewire): array => collect(TableFilterOptions::query($livewire, 'audit_log_filters', 'module')
                                ->reorder()
                                ->select('module')
                                ->distinct()
                                ->orderBy('module')
                                ->pluck('module', 'module')
                                ->toArray())
                                ->mapWithKeys(fn (string $label, string $value): array => [$value => self::translateModule($label)])
                                ->toArray())
                            ->native(false)
                            ->searchable()
                            ->live(),

                        Select::make('action')
                            ->label(__('audit_logs.fields.action'))
                            ->options(fn (HasTable $livewire): array => collect(TableFilterOptions::query($livewire, 'audit_log_filters', 'action')
                                ->reorder()
                                ->select('action')
                                ->distinct()
                                ->orderBy('action')
                                ->pluck('action', 'action')
                                ->toArray())
                                ->mapWithKeys(fn (string $label, string $value): array => [$value => self::translateAction($label)])
                                ->toArray())
                            ->native(false)
                            ->searchable()
                            ->live(),

                        DatePicker::make('from_date')
                            ->label(__('audit_logs.fields.from_date'))
                            ->placeholder(__('audit_logs.placeholders.date'))
                            ->displayFormat('d-M-Y')
                            ->maxDate(Carbon::today())
                            ->native(false),

                        DatePicker::make('to_date')
                            ->label(__('audit_logs.fields.to_date'))
                            ->placeholder(__('audit_logs.placeholders.date'))
                            ->displayFormat('d-M-Y')
                            ->minDate(fn (Get $get) => $get('from_date'))
                            ->afterOrEqual('from_date')
                            ->maxDate(Carbon::today())
                            ->native(false),
                    ])
                    ->columns(4)
                    ->columnSpanFull()
                    ->query(function (Builder $query, array $data): Builder {
                        foreach (['from_date', 'to_date'] as $field) {
                            if (filled($data[$field] ?? null) && ! self::validDate($data[$field])) {
                                return $query->whereRaw('1 = 0');
                            }
                        }
                        if (filled($data['from_date'] ?? null) && filled($data['to_date'] ?? null)
                            && $data['from_date'] > $data['to_date']) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query
                            ->when(
                                filled($data['action'] ?? null),
                                fn (Builder $query): Builder => $query->where('action', $data['action'])
                            )
                            ->when(
                                filled($data['module'] ?? null),
                                fn (Builder $query): Builder => $query->where('module', $data['module'])
                            )
                            ->when(
                                filled($data['from_date'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '>=', $data['from_date'])
                            )
                            ->when(
                                filled($data['to_date'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '<=', $data['to_date'])
                            );
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->recordActions([])
            ->toolbarActions([]);
    }

    protected static function translateAction(?string $value): string
    {
        if (blank($value)) {
            return '-';
        }

        $key = str($value)->snake()->toString();
        $translated = __('audit_logs.values.actions.'.$key);

        return $translated === 'audit_logs.values.actions.'.$key ? (string) $value : $translated;
    }

    private static function validDate(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    protected static function translateModule(?string $value): string
    {
        if (blank($value)) {
            return '-';
        }

        $key = str($value)->snake()->toString();
        $translated = __('audit_logs.values.modules.'.$key);

        return $translated === 'audit_logs.values.modules.'.$key ? (string) $value : $translated;
    }

    protected static function scopedQuery(): Builder
    {
        return AuditLogResource::getEloquentQuery();
    }
}
