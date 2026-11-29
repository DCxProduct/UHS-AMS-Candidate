<?php

namespace App\Filament\Admin\Resources\AuditLogs\Tables;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Models\SystemUser;
use App\Models\User;
use App\Support\CaseInsensitiveSearch;
use App\Support\LocalizedDate;
use App\Support\StaffRoles;
use App\Support\TableFilterOptions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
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
            ->modifyQueryUsing(fn (Builder $query): Builder => self::privilegedActivityQuery($query))
            ->columns([
                TextColumn::make('module')
                    ->label(__('audit_logs.fields.module'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyMapped($query, 'module', $search, __('audit_logs.values.modules')))
                    ->formatStateUsing(fn (?string $state): string => self::translateModule($state)),

                TextColumn::make('action')
                    ->label(__('audit_logs.fields.action'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyMapped($query, 'action', $search, __('audit_logs.values.actions')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::translateAction($state))
                    ->color(fn (?string $state): string => match ($state) {
                        'created', 'login' => 'success',
                        'updated', 'logout', 'reverted' => 'warning',
                        'deleted' => 'danger',
                        'cleared' => 'danger',
                        'downloaded', 'notified' => 'info',
                        default => 'info',
                    }),

                TextColumn::make('actor_name')
                    ->label(__('audit_logs.fields.actor'))
                    ->placeholder(__('audit_logs.values.system'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $query) use ($search): void {
                        CaseInsensitiveSearch::apply($query, 'actor_name', $search);
                        if (str_contains(CaseInsensitiveSearch::normalize(__('audit_logs.values.system')), CaseInsensitiveSearch::normalize($search))) {
                            $query->orWhere(fn (Builder $missing): Builder => $missing->whereNull('actor_name')->orWhere('actor_name', ''));
                        }
                    }))
                    ->wrap(),

                TextColumn::make('created_at')
                    ->label(__('audit_logs.fields.created_at'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::auditDateTime($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, $query->getModel()->qualifyColumn('created_at'), $search)),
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
                            ->label(__('audit_logs.fields.created_at'))
                            ->placeholder(__('audit_logs.placeholders.date'))
                            ->displayFormat('d-m-Y')
                            ->maxDate(Carbon::today())
                            ->native(false),
                    ])
                    ->columns(4)
                    ->columnSpanFull()
                    ->query(function (Builder $query, array $data): Builder {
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
                                fn (Builder $query): Builder => $query->whereDate('created_at', $data['from_date'])
                            );
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(3)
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

    protected static function privilegedActivityQuery(Builder $query): Builder
    {
        if (! Schema::hasColumn('audit_logs', 'actor_role')) {
            return $query->whereHasMorph('actor', [User::class, SystemUser::class], function (Builder $query, string $type): void {
                if ($type === User::class) {
                    $query
                        ->where('registration_type', 'admin')
                        ->orWhereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', StaffRoles::AUDITED));

                    return;
                }

                $query->where(function (Builder $query): void {
                    $query
                        ->where('roles', 'like', '%admin%')
                        ->orWhere('roles', 'like', '%registrar%')
                        ->orWhere('roles', 'like', '%cashier%');
                });
            });
        }

        return $query
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('actor_role', StaffRoles::AUDITED)
                    ->orWhere(function (Builder $query): void {
                        $query
                            ->whereNull('actor_role')
                            ->whereHasMorph('actor', [User::class, SystemUser::class], function (Builder $query, string $type): void {
                                if ($type === User::class) {
                                    $query
                                        ->where('registration_type', 'admin')
                                        ->orWhereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', StaffRoles::AUDITED));

                                    return;
                                }

                                $query->where(function (Builder $query): void {
                                    $query
                                        ->where('roles', 'like', '%admin%')
                                        ->orWhere('roles', 'like', '%registrar%')
                                        ->orWhere('roles', 'like', '%cashier%');
                                });
                            });
                    });
            });
    }
}
