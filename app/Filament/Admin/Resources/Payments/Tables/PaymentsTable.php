<?php

namespace App\Filament\Admin\Resources\Payments\Tables;

use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\User;
use App\Support\CandidateNumber;
use App\Support\CaseInsensitiveSearch;
use App\Support\FormEntryData;
use App\Support\LocalizedDate;
use App\Support\LocalizedNumber;
use App\Support\OfficialReport;
use App\Support\TablePdfExporter;
use App\Support\WorkflowStageMessages;
use App\Support\WorkflowStatusSearch;
use App\Support\TableFilterOptions;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;

class PaymentsTable
{
    public static function isValidReportTimeRange(?string $fromTime, ?string $toTime, ?string $fromDate = null, ?string $toDate = null): bool
    {
        $fromTime = self::normalizeReportTime($fromTime);
        $toTime = self::normalizeReportTime($toTime);

        if (
            $fromTime === null || $toTime === null ||
            (filled($fromDate) && self::normalizeReportDate($fromDate) === null) ||
            (filled($toDate) && self::normalizeReportDate($toDate) === null)
        ) {
            return false;
        }

        $fromDate = self::normalizeReportDate($fromDate);
        $toDate = self::normalizeReportDate($toDate);

        if ($fromDate !== null && $toDate !== null) {
            return ($fromDate.' '.$fromTime) <= ($toDate.' '.$toTime);
        }

        return $fromDate !== null || $toDate !== null || $fromTime <= $toTime;
    }

    public static function normalizeReportTime(mixed $time): ?string
    {
        if (! is_string($time) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', trim($time))) {
            return null;
        }

        return substr(trim($time), 0, 5);
    }

    public static function normalizeReportDate(mixed $date): ?string
    {
        if (! is_string($date) || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:$|[ T])/', trim($date), $parts)) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? substr(trim($date), 0, 10)
            : null;
    }

    /** Select the displayed entry before searching, so an older application cannot match. */
    protected static function matchedEntrySearchQuery(): Builder
    {
        $entry = CustomFormEntry::query();
        $legacy = CustomFormEntry::query()->from('custom_form_entries as payment_search_entry')
            ->select('payment_search_entry.id')
            ->whereColumn('payment_search_entry.custom_form_id', 'payments.form_id')
            ->where(function (Builder $owners): void {
                $columns = array_filter(['created_by', 'user_id', 'created_by_id'], fn (string $column): bool => Schema::hasColumn('custom_form_entries', $column));
                if ($columns === []) {
                    $owners->whereRaw('1 = 0');
                }
                foreach ($columns as $column) {
                    $owners->orWhereColumn('payment_search_entry.'.$column, 'payments.users_id');
                }
            })->orderByDesc('payment_search_entry.id')->limit(1);

        return $entry->where(function (Builder $selected) use ($legacy): void {
            if (Schema::hasColumn('payments', 'custom_form_entry_id')) {
                $selected->whereColumn('custom_form_entries.id', 'payments.custom_form_entry_id')
                    ->orWhere(fn (Builder $fallback): Builder => $fallback->whereNull('payments.custom_form_entry_id')
                        ->where('custom_form_entries.id', $legacy));
            } else {
                $selected->where('custom_form_entries.id', $legacy);
            }
        });
    }

    protected static function applyMatchedEntrySearch(Builder $query, Closure $search): Builder
    {
        $entry = self::matchedEntrySearchQuery();
        $search($entry);

        return $query->whereExists($entry->selectRaw('1')->toBase());
    }

    protected static function applyMissingEntryFields(Builder $query, array $keys): Builder
    {
        $entry = self::matchedEntrySearchQuery()->where(function (Builder $present) use ($keys): void {
            foreach ($keys as $key) {
                $column = $present->getGrammar()->wrap('data->'.$key);
                $present->orWhereRaw("TRIM(COALESCE({$column}, '')) <> ''");
            }
        });

        return $query->whereNotExists($entry->selectRaw('1')->toBase());
    }

    public static function applyEntryNameSearch(Builder $query, string $search, bool $latin): Builder
    {
        $suffix = $latin ? 'en' : 'kh';
        $first = 'data->first_name_'.$suffix;
        $last = 'data->last_name_'.$suffix;
        $full = 'data->full_name_'.$suffix;
        $grammar = $query->getGrammar();
        $firstSql = "COALESCE(".$grammar->wrap($first).", '')";
        $lastSql = "COALESCE(".$grammar->wrap($last).", '')";
        $join = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? "CONCAT({$firstSql}, ' ', {$lastSql})"
            : "({$firstSql} || ' ' || {$lastSql})";

        return $query->where(function (Builder $names) use ($search, $first, $last, $full, $firstSql, $lastSql, $join): void {
            $names->where(function (Builder $split) use ($search, $first, $last, $join): void {
                CaseInsensitiveSearch::applyAny($split, [$first, $last], $search);
                $split->orWhereRaw("LOWER(TRIM({$join})) LIKE ?", ['%'.CaseInsensitiveSearch::normalize($search).'%']);
            })->orWhere(function (Builder $fallback) use ($search, $full, $firstSql, $lastSql): void {
                $fallback->whereRaw("TRIM({$firstSql}) = ''")->whereRaw("TRIM({$lastSql}) = ''");
                CaseInsensitiveSearch::applyCast($fallback, $full, $search);
            });
        });
    }

    protected static function applyNameSearch(Builder $query, string $search, bool $latin): Builder
    {
        $suffix = $latin ? 'en' : 'kh';

        return $query->where(function (Builder $names) use ($search, $latin, $suffix): void {
            self::applyMatchedEntrySearch($names, fn (Builder $entry): Builder => self::applyEntryNameSearch($entry, $search, $latin));
            $names->orWhere(function (Builder $fallback) use ($search, $latin, $suffix): void {
                self::applyMissingEntryFields($fallback, ['first_name_'.$suffix, 'last_name_'.$suffix, 'full_name_'.$suffix]);
                $fallback->whereHas('user', function (Builder $owner) use ($search, $latin): void {
                    if (! $latin) {
                        CaseInsensitiveSearch::applyCast($owner, 'name', $search);

                        return;
                    }
                    $owner->where(function (Builder $names) use ($search): void {
                        CaseInsensitiveSearch::applyCast($names, 'name_latin', $search);
                        $names->orWhere(function (Builder $name) use ($search): void {
                            $name->where(fn (Builder $blank): Builder => $blank->whereNull('name_latin')->orWhere('name_latin', ''));
                            CaseInsensitiveSearch::applyCast($name, 'name', $search);
                        });
                    });
                });
            });
        });
    }

    protected static function applyEntryFieldSearch(Builder $query, string $key, string $search, string $ownerColumn, bool $date = false): Builder
    {
        return $query->where(function (Builder $fields) use ($key, $search, $ownerColumn, $date): void {
            self::applyMatchedEntrySearch($fields, fn (Builder $entry): Builder => $date
                ? CaseInsensitiveSearch::applyDate($entry, 'data->'.$key, $search)
                : FormEntryData::applyJsonLikeFilter($entry, [$key], $search));
            $fields->orWhere(function (Builder $fallback) use ($key, $search, $ownerColumn, $date): void {
                self::applyMissingEntryFields($fallback, [$key]);
                $fallback->whereHas('user', fn (Builder $owner): Builder => $date
                    ? CaseInsensitiveSearch::applyDate($owner, $ownerColumn, $search)
                    : CaseInsensitiveSearch::applyCast($owner, $ownerColumn, $search));
            });
        });
    }

    public static function applyEntryGenderSearch(Builder $query, string $search): Builder
    {
        return FormEntryData::applyFieldSearch($query, ['gender'], $search, labels: [
            'male' => ['Male', 'ប្រុស'], 'female' => ['Female', 'ស្រី'],
        ]);
    }

    public static function applyReceiverSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas('receivedBy', function (Builder $receiver) use ($search): void {
            $receiver->where(function (Builder $name) use ($search): void {
                CaseInsensitiveSearch::applyCast($name, 'name', $search);
                $name->orWhere(function (Builder $fallback) use ($search): void {
                    $fallback->where(fn (Builder $blank): Builder => $blank->whereNull('name')->orWhere('name', ''));
                    CaseInsensitiveSearch::applyCast($fallback, 'username', $search);
                });
            });
        });
    }

    public static function applyPaymentSourceSearch(Builder $query, string $search): Builder
    {
        $term = CaseInsensitiveSearch::normalize($search);
        $sources = array_filter(['candidate', 'ams'], fn (string $source): bool => collect(['en', 'km'])
            ->contains(fn (string $locale): bool => str_contains(CaseInsensitiveSearch::normalize($source.' '.__('payments.payment_sources.'.$source, [], $locale)), $term)));

        return $query->whereRaw("LOWER(COALESCE(payments.status_payt, '')) = 'paid'")
            ->where(function (Builder $matches) use ($sources): void {
                $matches->whereRaw('1 = 0');
                foreach ($sources as $source) {
                    if (! Schema::hasColumn('payments', 'integration_source')) {
                        if ($source === 'candidate') {
                            $matches->orWhereRaw('1 = 1');
                        }
                    } else {
                        $matches->orWhereRaw("LOWER(COALESCE(payments.integration_source, '')) ".($source === 'ams' ? '=' : '<>')." 'ams'");
                    }
                }
            });
    }

    protected static function applyMoneySearch(Builder $query, string $column, string $search, string $currency): Builder
    {
        // Filament splits a formatted amount and its currency suffix into separate terms.
        if (trim($search) === $currency) {
            return $query->whereNotNull($column);
        }

        return CaseInsensitiveSearch::applyCast($query, $column, $search);
    }

    protected static function applyPaymentMethodSearch(Builder $query, string $search): Builder
    {
        $labels = [];
        foreach (PaymentType::query()->get(['key', 'method']) as $type) {
            $labels[$type->key] = array_map(fn (string $locale): string => __('payment_types.options.methods.'.($type->method ?: 'cash'), [], $locale), ['en', 'km']);
        }
        foreach (['cash', 'aba', 'wing', 'acleda', 'other', 'bank'] as $key) {
            $labels[$key] ??= array_map(fn (string $locale): string => __('payment_types.options.methods.'.($key === 'cash' ? 'cash' : 'bank'), [], $locale), ['en', 'km']);
        }

        return $query->where(function (Builder $methods) use ($search, $labels): void {
            CaseInsensitiveSearch::applyMapped($methods, 'payments.type_payment', $search, $labels);
            $term = CaseInsensitiveSearch::normalize($search);
            if (collect(['en', 'km'])->contains(fn (string $locale): bool => str_contains(CaseInsensitiveSearch::normalize(__('payment_types.options.methods.bank', [], $locale)), $term))) {
                $known = PaymentType::query()->pluck('key')->map(fn ($key): string => CaseInsensitiveSearch::normalize($key))->all();
                $methods->orWhere(function (Builder $unknown) use ($known): void {
                    $unknown->whereNotNull('payments.type_payment')->where('payments.type_payment', '<>', '');
                    $unknown->whereRaw('LOWER(payments.type_payment) NOT IN ('.implode(', ', array_fill(0, count($known) + 1, '?')).')', [...$known, 'cash']);
                });
            }
        });
    }

    protected static function applyBankSearch(Builder $query, string $search): Builder
    {
        $labels = [];
        foreach (PaymentType::query()->get(['key', 'method', 'abbreviation', 'name_en', 'name_kh']) as $type) {
            if ($type->method !== 'cash') {
                $labels[$type->key] = $type->abbreviation ?: [$type->name_en, $type->name_kh];
            }
        }
        foreach (['aba', 'wing', 'acleda', 'other'] as $key) {
            $labels[$key] ??= array_map(fn (string $locale): string => __('payments.options.type_payment.'.$key, [], $locale), ['en', 'km']);
        }

        return $query->where(function (Builder $banks) use ($search, $labels): void {
            $banks->whereRaw("LOWER(COALESCE(payments.type_payment, '')) <> 'cash'")
                ->whereDoesntHave('paymentType', fn (Builder $type): Builder => $type->where('method', 'cash'));
            CaseInsensitiveSearch::applyMapped($banks, 'payments.type_payment', $search, $labels);
        });
    }

    protected static function applyPaymentStatusSearch(Builder $query, string $search): Builder
    {
        $labels = [];
        foreach (['paid', 'unpaid', 'pending', 'return'] as $state) {
            $labels[$state] = array_map(fn (string $locale): string => __('payments.options.status_payt.'.$state, [], $locale), ['en', 'km']);
        }

        return $query->where(function (Builder $statuses) use ($search, $labels): void {
            CaseInsensitiveSearch::applyMapped($statuses, 'payments.status_payt', $search, $labels);
            if (Schema::hasColumn('payments', 'custom_form_entry_id')) {
                foreach (['paid' => 'status_message', 'unpaid' => 'payment_statuses.unpaid_status_message'] as $state => $path) {
                    $statuses->orWhere(function (Builder $stateQuery) use ($state, $path, $search): void {
                        $stateQuery->whereRaw('LOWER(payments.status_payt) = ?', [$state])
                            ->whereHas('customFormEntry', fn (Builder $entry): Builder => WorkflowStatusSearch::applyStageText($entry, 'payment', $path, $search));
                    });
                }
            }
        });
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['receivedBy', 'paymentType', 'customFormEntry']))
            ->selectable()
            ->recordAction(null)
            ->recordUrl(null)
            ->summaries(pageCondition: false, allTableCondition: true)
            ->searchPlaceholder(__('payments.search'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('row_number')
                    ->label(__('payments.table.no'))
                    ->rowIndex()
                    ->formatStateUsing(fn ($state): string => LocalizedNumber::digits($state))
                    ->alignCenter()
                    ->width('60px')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('candidate_id')
                    ->label(__('candidate_entrance_statistics.student_id'))
                    ->getStateUsing(fn (Payment $record): string => self::candidateId($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMatchedEntrySearch($query, fn (Builder $entry): Builder => CandidateNumber::applySearch($entry, 'custom_form_entries.candidate_id', $search)))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('form.display_name')
                    ->label(__('payments.table.form'))
                    ->badge()
                    ->getStateUsing(fn (Payment $record): string => $record->form?->display_name ?: $record->form?->name ?: '-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('form', fn (Builder $form): Builder => CaseInsensitiveSearch::applyCast($form, 'name', $search)))
                    ->toggleable(),

                TextColumn::make('name_khmer')
                    ->label(__('payments.table.name_khmer'))
                    ->getStateUsing(fn (Payment $record): string => self::khmerName($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyNameSearch($query, $search, false))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('name_latin')
                    ->label(__('payments.table.name_latin'))
                    ->getStateUsing(fn (Payment $record): string => self::latinName($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyNameSearch($query, $search, true))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('gender')
                    ->label(__('payments.table.gender'))
                    ->badge()
                    ->alignCenter()
                    ->getStateUsing(fn (Payment $record): string => self::genderLabel(self::entryValue($record, 'gender')))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMatchedEntrySearch($query, fn (Builder $entry): Builder => self::applyEntryGenderSearch($entry, $search)))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('phone_number')
                    ->label(__('payments.table.phone_number'))
                    ->getStateUsing(fn (Payment $record): string => self::entryValue($record, 'phone_number', $record->user?->phone))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyEntryFieldSearch($query, 'phone_number', $search, 'phone'))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('date_of_birth')
                    ->label(__('payments.table.date_of_birth'))
                    ->getStateUsing(fn (Payment $record): string => self::dateOfBirth($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyEntryFieldSearch($query, 'date_of_birth', $search, 'date_of_birth', true))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('major')
                    ->label(__('payments.table.major'))
                    ->badge()
                    ->getStateUsing(fn (Payment $record): string => self::major($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMatchedEntrySearch($query, fn (Builder $entry): Builder => FormEntryData::applyJsonLikeFilter($entry, FormEntryData::majorKeys(), $search)))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('receipt_number')
                    ->label(__('payments.table.receipt_number'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyCast($query, 'payments.receipt_number', $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('exchange_rate')
                    ->label(__('payments.table.exchange_rate'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMoneySearch($query, 'payments.exchange_rate', $search, '៛'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => blank($state) ? '-' : number_format((float) $state, 2).' ៛')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('type_payment')
                    ->label(__('payments.table.type_payment'))
                    ->alignCenter()
                    ->getStateUsing(fn (Payment $record): string => $record->payment_method_label)
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyPaymentMethodSearch($query, $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('bank_name')
                    ->label(__('payments.table.bank'))
                    ->getStateUsing(fn (Payment $record): string => $record->bank_name)
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyBankSearch($query, $search))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('amount_usd')
                    ->label(__('payments.table.amount_usd'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMoneySearch($query, 'payments.amount_usd', $search, '$'))
                    ->formatStateUsing(fn ($state): string => blank($state) ? '-' : number_format((float) $state, 2).'$')
                    ->summarize(
                        Sum::make('amount_usd_total')
                            ->label(__('payments.summary.total_usd'))
                            ->numeric(2)
                            ->suffix('$')
                            ->extraAttributes(['class' => 'payment-total-summary']),
                    )
                    ->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('amount_kh')
                    ->label(__('payments.table.amount_kh'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyMoneySearch($query, 'payments.amount_kh', $search, '៛'))
                    ->formatStateUsing(fn ($state): string => blank($state) ? '-' : number_format((float) $state, 2).' ៛')
                    ->summarize(
                        Sum::make('amount_khr_total')
                            ->label(__('payments.summary.total_khr'))
                            ->numeric(2)
                            ->suffix(' ៛')
                            ->extraAttributes(['class' => 'payment-total-summary']),
                    )
                    ->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('status_payt')
                    ->label(__('payments.table.status_payt'))
                    ->badge()
                    ->alignCenter()
                    ->formatStateUsing(fn (?string $state, Payment $record): string => self::paymentStatusLabel($record, $state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyPaymentStatusSearch($query, $search))
                    ->color(fn (?string $state): string => match (strtolower((string) $state)) {
                        'paid' => 'success',
                        'return' => 'danger',
                        default => 'warning',
                    })
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('payment_source')
                    ->label(__('payments.table.payment_source'))
                    ->badge()
                    ->alignCenter()
                    ->getStateUsing(fn (Payment $record): string => $record->paymentSourceLabel())
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyPaymentSourceSearch($query, $search))
                    ->color(fn (Payment $record): string => $record->paidViaAms() ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('datetime_pay')
                    ->label(__('payments.table.datetime_pay'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, 'payments.datetime_pay', $search))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::dayMonthYear($state))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('received_by')
                    ->label(__('payments.table.received_by'))
                    ->getStateUsing(fn (Payment $record): string => self::receiverName($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applyReceiverSearch($query, $search))
                    ->toggleable(isToggledHiddenByDefault: false),

            ])
            ->filters([
                Filter::make('payment_filters')
                    ->label(new HtmlString('&nbsp;'))
                    ->schema([
                        DatePicker::make('from_date')
                            ->label(__('payments.table.from_date'))
                            ->placeholder(__('payments.placeholders.from_date'))
                            ->default(today()->toDateString())
                            ->displayFormat('d-M-Y')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->maxDate(fn (Get $get) => filled($get('to_date'))
                                ? Carbon::parse($get('to_date'))
                                : now())
                            ->live(),

                        DatePicker::make('to_date')
                            ->label(__('payments.table.to_date'))
                            ->placeholder(__('payments.placeholders.to_date'))
                            ->default(today()->toDateString())
                            ->displayFormat('d-M-Y')
                            ->native(false)
                            ->closeOnDateSelection()
                            ->minDate(fn (Get $get) => filled($get('from_date'))
                                ? Carbon::parse($get('from_date'))
                                : null)
                            ->maxDate(now())
                            ->live(),

                        ViewField::make('from_time')
                            ->view('filament.admin.fields.bounded-time-picker')
                            ->label(__('payments.table.from_time'))
                            ->live(),

                        ViewField::make('to_time')
                            ->view('filament.admin.fields.bounded-time-picker')
                            ->label(__('payments.table.to_time'))
                            ->live(),

                        Select::make('received_by')
                            ->label(__('payments.table.received_by'))
                            ->placeholder(__('payments.placeholders.received_by'))
                            ->options(fn (HasTable $livewire): array => self::dynamicReceiverOptions(TableFilterOptions::query($livewire, 'payment_filters', 'received_by')))
                            ->getOptionLabelUsing(function (mixed $value): ?string {
                                if (blank($value)) {
                                    return null;
                                }

                                // The selected cashier may have no payments matching the other filters.
                                $receiver = User::query()->find($value, ['id', 'name', 'username']);

                                return (string) ($receiver?->name ?: $receiver?->username ?: '-');
                            })
                            ->default(fn (): ?string => auth()->check() ? (string) auth()->id() : null)
                            ->native(false)
                            ->searchable()
                            ->live(),

                        Select::make('major')
                            ->label(__('payments.table.major'))
                            ->placeholder(__('payments.placeholders.major'))
                            ->options(fn (HasTable $livewire): array => self::dynamicMajorOptions(TableFilterOptions::query($livewire, 'payment_filters', 'major')))
                            ->native(false)
                            ->searchable()
                            ->live(),

                        Select::make('form_id')
                            ->label(__('payments.table.form'))
                            ->placeholder(__('payments.placeholders.form'))
                            ->options(fn (HasTable $livewire): array => self::dynamicFormOptions(TableFilterOptions::query($livewire, 'payment_filters', 'form_id')))
                            ->native(false)
                            ->searchable()
                            ->live(),

                        Select::make('receipt_number')
                            ->label(__('payments.table.receipt_number'))
                            ->placeholder(__('payments.placeholders.receipt_number'))
                            ->options(fn (HasTable $livewire): array => self::dynamicReceiptOptions(TableFilterOptions::query($livewire, 'payment_filters', 'receipt_number')))
                            ->native(false)
                            ->searchable()
                            ->live(),


                    ])
                    ->columns(4)
                    ->columnSpanFull()
                    ->query(function (Builder $query, array $data): Builder {
                        $fromTime = self::normalizeReportTime($data['from_time'] ?? null);
                        $toTime = self::normalizeReportTime($data['to_time'] ?? null);
                        $fromDate = self::normalizeReportDate($data['from_date'] ?? null);
                        $toDate = self::normalizeReportDate($data['to_date'] ?? null);

                        if (
                            (filled($data['from_time'] ?? null) && $fromTime === null) ||
                            (filled($data['to_time'] ?? null) && $toTime === null) ||
                            (filled($data['from_date'] ?? null) && $fromDate === null) ||
                            (filled($data['to_date'] ?? null) && $toDate === null) ||
                            ! self::isValidReportTimeRange($fromTime ?? '00:00', $toTime ?? '23:59', $fromDate, $toDate)
                        ) {
                            return $query->whereRaw('1 = 0');
                        }

                        $paidAt = $fromTime !== null || $toTime !== null
                            ? self::paymentTimestampExpression($query)
                            : $query->getModel()->qualifyColumn('datetime_pay');

                        return $query
                            ->when(
                                filled($data['receipt_number'] ?? null),
                                fn (Builder $query): Builder => $query->where('receipt_number', $data['receipt_number'])
                            )
                            ->when(
                                filled($data['major'] ?? null),
                                fn (Builder $query): Builder => $query->whereIn('id', self::paymentIdsForMajor((string) $data['major']))
                            )
                            ->when(
                                filled($data['form_id'] ?? null),
                                fn (Builder $query): Builder => $query->where('form_id', $data['form_id'])
                            )
                            ->when(
                                filled($data['received_by'] ?? null) && $data['received_by'] !== 'all',
                                fn (Builder $query): Builder => $query->where('received_by', $data['received_by'])
                            )
                            ->when(
                                $fromDate !== null,
                                fn (Builder $query): Builder => $query->where($paidAt, '>=', $fromDate.' '.($fromTime ?? '00:00').':00')
                            )
                            ->when(
                                $toDate !== null,
                                fn (Builder $query): Builder => $query->where($paidAt, '<', Carbon::parse($toDate.' '.($toTime ?? '23:59'))->addMinute()->format('Y-m-d H:i:s'))
                            )
                            ->when(
                                $fromDate === null && $fromTime !== null,
                                fn (Builder $query): Builder => $query->whereTime($paidAt, '>=', $fromTime.':00')
                            )
                            ->when(
                                $toDate === null && $toTime !== null,
                                fn (Builder $query): Builder => $query->whereTime($paidAt, '<=', $toTime.':59.999999')
                            );
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(6)
            ->recordActions([
                EditAction::make()
                    ->label(__('payments.actions.edit'))
                    ->icon('heroicon-o-pencil-square'),
            ]);
    }

    protected static function paymentTimestampExpression(Builder $query): Expression
    {
        $grammar = $query->getQuery()->getGrammar();
        $paidAt = $grammar->wrap($query->getModel()->qualifyColumn('datetime_pay'));
        $createdAt = $grammar->wrap($query->getModel()->qualifyColumn('created_at'));

        // Older payment forms saved only the date. Use the same-day recording
        // timestamp when the stored payment clock is missing, without rewriting history.
        $missingClock = match ($query->getConnection()->getDriverName()) {
            'pgsql' => "{$paidAt}::time = TIME '00:00:00'",
            'sqlite' => "strftime('%H:%M:%f', {$paidAt}) = '00:00:00.000'",
            default => "TIME({$paidAt}) = '00:00:00'",
        };

        return new Expression("CASE WHEN {$missingClock} AND DATE({$paidAt}) = DATE({$createdAt}) THEN {$createdAt} ELSE {$paidAt} END");
    }

    protected static function paymentStatusLabel(Payment $record, ?string $state = null): string
    {
        $state = strtolower((string) ($state ?? $record->status_payt));
        // Workflow labels require the exact application link; legacy standalone
        // receipts retain their original label rather than matching another entry.
        $entry = Schema::hasColumn('payments', 'custom_form_entry_id') && filled($record->custom_form_entry_id)
            ? $record->customFormEntry
            : null;

        return ($entry ? WorkflowStageMessages::paymentStatusLabel($entry, $state) : null)
            ?? __('payments.options.status_payt.'.$state);
    }

    protected static function matchedEntry(Payment $record): ?CustomFormEntry
    {
        if (Schema::hasColumn('payments', 'custom_form_entry_id') && filled($record->custom_form_entry_id)) {
            return $record->customFormEntry;
        }

        if (blank($record->users_id) || blank($record->form_id)) {
            return null;
        }

        return CustomFormEntry::query()
            ->where('custom_form_id', $record->form_id)
            ->where(function (Builder $query) use ($record): void {
                if (Schema::hasColumn('custom_form_entries', 'created_by')) {
                    $query->orWhere('created_by', $record->users_id);
                }

                if (Schema::hasColumn('custom_form_entries', 'user_id')) {
                    $query->orWhere('user_id', $record->users_id);
                }

                if (Schema::hasColumn('custom_form_entries', 'created_by_id')) {
                    $query->orWhere('created_by_id', $record->users_id);
                }
            })
            ->latest('id')
            ->first();
    }

    protected static function entryValue(Payment $record, string $key, mixed $fallback = null): string
    {
        $entry = self::matchedEntry($record);
        $value = data_get($entry?->data, $key);

        if (blank($value)) {
            $value = $fallback;
        }

        return blank($value) ? '-' : (string) $value;
    }

    protected static function candidateId(Payment $record): string
    {
        $candidateId = self::matchedEntry($record)?->candidate_id;

        return blank($candidateId) ? '-' : CandidateNumber::format($candidateId);
    }

    protected static function khmerName(Payment $record): string
    {
        $entry = self::matchedEntry($record);

        $splitName = trim(collect([
            data_get($entry?->data, 'first_name_kh'),
            data_get($entry?->data, 'last_name_kh'),
        ])->filter()->join(' '));

        if (filled($splitName)) {
            return $splitName;
        }

        return self::entryValue($record, 'full_name_kh', $record->user?->name);
    }

    protected static function latinName(Payment $record): string
    {
        $entry = self::matchedEntry($record);

        $splitName = trim(collect([
            data_get($entry?->data, 'first_name_en'),
            data_get($entry?->data, 'last_name_en'),
        ])->filter()->join(' '));

        if (filled($splitName)) {
            return strtoupper($splitName);
        }

        $fallback = $record->user?->name_latin ?: $record->user?->name;

        return strtoupper(self::entryValue($record, 'full_name_en', $fallback));
    }

    protected static function dateOfBirth(Payment $record): string
    {
        $value = self::entryValue($record, 'date_of_birth', $record->user?->date_of_birth);

        if ($value === '-') {
            return '-';
        }

        return LocalizedDate::dayMonthYear($value);
    }

    protected static function major(Payment $record): string
    {
        $entry = self::matchedEntry($record);

        return FormEntryData::majorLabel($entry?->data);
    }

    protected static function majorKey(Payment $record): string
    {
        $entry = self::matchedEntry($record);

        return (string) FormEntryData::firstFilled($entry?->data, FormEntryData::majorKeys(), '-');
    }

    protected static function genderLabel(string $state): string
    {
        return match (strtolower($state)) {
            'male' => app()->getLocale() === 'km' ? 'ប្រុស' : 'Male',
            'female' => app()->getLocale() === 'km' ? 'ស្រី' : 'Female',
            default => $state,
        };
    }

    protected static function receiverName(Payment $record): string
    {
        $receiver = $record->receivedBy;

        return (string) ($receiver?->name ?: $receiver?->username ?: '-');
    }

    /**
     * Cashiers who have recorded at least one payment.
     */
    protected static function dynamicReceiverOptions(?Builder $query = null): array
    {
        $receiverIds = ($query ?? PaymentResource::getEloquentQuery())
            ->whereNotNull('received_by')
            ->pluck('received_by')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();


        $cashiers = User::query()
            ->whereIn('id', array_unique($receiverIds))
            ->orderBy('name')
            ->get(['id', 'name', 'username'])
            ->mapWithKeys(fn (User $user): array => [(string) $user->id => (string) ($user->name ?: $user->username)])
            ->toArray();

        return $cashiers;
    }

    protected static function dynamicFormOptions(?Builder $query = null): array
    {
        return ($query ?? PaymentResource::getEloquentQuery())
            ->with('form:id,name')
            ->get()
            ->filter(fn (Payment $record): bool => filled($record->form_id) && $record->form !== null)
            ->mapWithKeys(fn (Payment $record): array => [
                (string) $record->form_id => (string) ($record->form->display_name ?: $record->form->name ?: '-'),
            ])
            ->toArray();
    }

    protected static function dynamicReceiptOptions(?Builder $query = null): array
    {
        return ($query ?? PaymentResource::getEloquentQuery())
            ->whereNotNull('receipt_number')
            ->pluck('receipt_number')
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $value): array => [$value => $value])
            ->toArray();
    }

    protected static function dynamicMajorOptions(?Builder $query = null): array
    {
        return ($query ?? PaymentResource::getEloquentQuery())
            ->get()
            ->map(fn (Payment $record): string => trim(self::majorKey($record)))
            ->filter(fn (string $value): bool => $value !== '' && $value !== '-')
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $value): array => [$value => FormEntryData::majorOptionLabel($value, $value)])
            ->toArray();
    }

    protected static function paymentIdsForMajor(string $major): array
    {
        return PaymentResource::getEloquentQuery()
            ->get()
            ->filter(fn (Payment $record): bool => self::majorKey($record) === $major)
            ->pluck('id')
            ->all();
    }

    protected static function dynamicTypePaymentOptions(): array
    {
        return PaymentType::activeOptions();
    }

    protected static function dynamicAmountUsdOptions(): array
    {
        return PaymentResource::getEloquentQuery()
            ->whereNotNull('amount_usd')
            ->pluck('amount_usd')
            ->map(fn (mixed $value): string => self::normalizeNumericFilterValue($value))
            ->filter()
            ->unique()
            ->sortBy(fn (string $value): float => (float) $value)
            ->mapWithKeys(fn (string $value): array => [$value => number_format((float) $value, 2).'$'])
            ->toArray();
    }

    protected static function dynamicAmountKhOptions(): array
    {
        return PaymentResource::getEloquentQuery()
            ->whereNotNull('amount_kh')
            ->pluck('amount_kh')
            ->map(fn (mixed $value): string => self::normalizeNumericFilterValue($value))
            ->filter()
            ->unique()
            ->sortBy(fn (string $value): float => (float) $value)
            ->mapWithKeys(fn (string $value): array => [$value => number_format((float) $value, 0).' ៛'])
            ->toArray();
    }

    protected static function normalizeNumericFilterValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    protected static function dynamicStatusPaymentOptions(): array
    {
        return PaymentResource::getEloquentQuery()
            ->whereNotNull('status_payt')
            ->pluck('status_payt')
            ->map(fn (?string $value): string => strtolower(trim((string) $value)))
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $value): array => [$value => __('payments.options.status_payt.'.$value)])
            ->toArray();
    }

    protected static function reportColumnDefinitions(): array
    {
        return [
            'row_number' => [
                'label' => __('payments.export.columns.no'),
                'value' => fn (Payment $record, int $rowNumber): string => LocalizedNumber::digits($rowNumber),
            ],
            'name_khmer' => [
                'label' => __('payments.export.columns.name_khmer'),
                'value' => fn (Payment $record): string => self::khmerName($record),
            ],
            'name_latin' => [
                'label' => __('payments.table.name_latin'),
                'value' => fn (Payment $record): string => self::latinName($record),
            ],
            'gender' => [
                'label' => __('payments.export.columns.gender'),
                'value' => fn (Payment $record): string => self::genderLabel(self::entryValue($record, 'gender')),
            ],
            'date_of_birth' => [
                'label' => __('payments.export.columns.date_of_birth'),
                'value' => fn (Payment $record): string => self::dateOfBirth($record),
            ],
            'datetime_pay' => [
                'label' => __('payments.export.columns.datetime_pay'),
                'value' => fn (Payment $record): string => LocalizedDate::dayMonthYear($record->datetime_pay),
            ],
            'receipt_number' => [
                'label' => __('payments.export.columns.receipt_number'),
                'value' => fn (Payment $record): string => blank($record->receipt_number) ? '-' : (string) $record->receipt_number,
            ],
            'amount_usd' => [
                'label' => __('payments.export.columns.amount_usd'),
                'value' => fn (Payment $record): string => blank($record->amount_usd) ? '-' : number_format((float) $record->amount_usd, 2).' $',
            ],
            'amount_kh' => [
                'label' => __('payments.export.columns.amount_kh'),
                'value' => fn (Payment $record): string => blank($record->amount_kh) ? '-' : number_format((float) $record->amount_kh, 2).' ៛',
            ],
            'type_payment' => [
                'label' => __('payments.export.columns.type_payment'),
                'value' => fn (Payment $record): string => $record->payment_method_label,
            ],
            'payment_source' => [
                'label' => __('payments.table.payment_source'),
                'value' => fn (Payment $record): string => $record->paymentSourceLabel(),
            ],
        ];
    }

    protected static function reportHeadings(): array
    {
        return collect(self::reportColumnDefinitions())
            ->map(fn (array $definition): string => $definition['label'])
            ->values()
            ->all();
    }

    protected static function reportRows(iterable $records): array
    {
        $definitions = self::reportColumnDefinitions();
        $rows = [];
        $rowNumber = 1;

        foreach ($records as $record) {
            if (! $record instanceof Payment) {
                continue;
            }

            $rows[] = collect($definitions)
                ->map(fn (array $definition): string => $definition['value']($record, $rowNumber))
                ->values()
                ->all();
            $rowNumber++;
        }

        return $rows;
    }

    protected static function reportSummary(iterable $records): array
    {
        $records = collect($records)
            ->filter(fn (mixed $record): bool => $record instanceof Payment);

        return [
            'count' => (string) $records->count(),
            'usd' => number_format((float) $records->sum(fn (Payment $record): float => (float) $record->amount_usd), 2),
            'khr' => number_format((float) $records->sum(fn (Payment $record): float => (float) $record->amount_kh), 2),
        ];
    }

    protected static function paymentTypeSummaryTable(iterable $records): array
    {
        $totals = [
            'cash' => ['count' => 0, 'usd' => 0.0, 'usd_count' => 0, 'khr' => 0.0, 'khr_count' => 0],
            'bank' => ['count' => 0, 'usd' => 0.0, 'usd_count' => 0, 'khr' => 0.0, 'khr_count' => 0],
        ];

        foreach ($records as $record) {
            if (! $record instanceof Payment) {
                continue;
            }

            $method = $record->payment_method_key;
            $totals[$method]['count']++;

            if (filled($record->amount_usd)) {
                $totals[$method]['usd'] += (float) $record->amount_usd;
                $totals[$method]['usd_count']++;
            }

            if (filled($record->amount_kh)) {
                $totals[$method]['khr'] += (float) $record->amount_kh;
                $totals[$method]['khr_count']++;
            }
        }

        return [
            'headings' => [
                __('payments.export.summary.payment_type'),
                __('payments.export.summary.count'),
                __('payments.export.summary.usd'),
                __('payments.export.summary.khr'),
            ],
            'rows' => collect(['cash', 'bank'])
                ->map(fn (string $method): array => [
                    __('payment_types.options.methods.'.$method),
                    (string) $totals[$method]['count'],
                    $totals[$method]['usd_count'] > 0 ? number_format($totals[$method]['usd'], 2).' $' : '-',
                    $totals[$method]['khr_count'] > 0 ? number_format($totals[$method]['khr'], 2).' ៛' : '-',
                ])
                ->all(),
        ];
    }

    protected static function reportSubtitle(mixed $reportDate = null, ?string $reportTimeRange = null): string
    {
        $subtitle = OfficialReport::subtitle($reportDate);

        return filled($reportTimeRange)
            ? $subtitle.__('payments.export.time_range', ['time' => $reportTimeRange])
            : $subtitle;
    }

    protected static function exportingUserName(): string
    {
        $user = auth()->user();

        return (string) ($user?->getFilamentName() ?? '');
    }

    protected static function reportFooterDateParts(mixed $reportDate = null): array
    {
        $date = LocalizedDate::formalDayMonthYearParts($reportDate ?? now());

        if (! $date) {
            return [];
        }

        return [
            ['text' => __('payments.export.footer.location')],
            ['text' => __('payments.export.footer.day_prefix')],
            ['text' => $date['day'], 'bold' => true],
            ['text' => __('payments.export.footer.month_prefix')],
            ['text' => $date['month'], 'bold' => true],
            ['text' => __('payments.export.footer.year_prefix')],
            ['text' => $date['year'], 'bold' => true],
        ];
    }

    protected static function reportFooterDateText(mixed $reportDate = null): string
    {
        return collect(self::reportFooterDateParts($reportDate))
            ->pluck('text')
            ->implode('');
    }

    protected static function reportSheet(iterable $records, mixed $reportDate = null, ?string $reportTimeRange = null): array
    {
        $records = collect($records);
        $summary = self::reportSummary($records);
        $rows = self::reportRows($records);
        $rows = array_map(
            fn (array $row): array => array_map(
                fn (string $value): string => str_replace(' ៛', '៛', $value),
                $row,
            ),
            $rows,
        );
        $summaryTable = self::paymentTypeSummaryTable($records);
        $summaryTable['rows'] = array_map(
            fn (array $row): array => array_map(
                fn (string $value): string => str_replace(' ៛', '៛', $value),
                $row,
            ),
            $summaryTable['rows'],
        );

        $sheet = OfficialReport::sheet(
            'Payment Records',
            __('payments.export.title'),
            self::reportHeadings(),
            $rows,
            [
                [__('payments.export.total_records'), $summary['count']],
                [__('payments.export.total_usd'), $summary['usd'].' $'],
                [__('payments.export.total_khr'), $summary['khr'].' ៛'],
            ],
            [1 => 8, 2 => 21, 3 => 29, 4 => 18, 5 => 24, 6 => 24, 7 => 16, 8 => 14, 9 => 22, 10 => 20, 11 => 20],
            footerText: __('payments.export.footer.handed_over_by'),
            footerColumn: 9,
            footerDateText: self::reportFooterDateText($reportDate),
            footerDateParts: self::reportFooterDateParts($reportDate),
            footerName: self::exportingUserName(),
            footerReceiverText: __('payments.export.footer.received_by'),
            summaryTable: $summaryTable,
            subtitle: self::reportSubtitle($reportDate, $reportTimeRange),
        );

        $dateOfBirthColumn = array_search(__('payments.export.columns.date_of_birth'), self::reportHeadings(), true);

        if ($dateOfBirthColumn !== false) {
            $sheet['options']['cellStyles'][OfficialReport::columnName($dateOfBirthColumn + 1).'11'] = 7;
        }

        return $sheet;
    }

    public static function downloadExcel(iterable $records, ?array $columnKeys = null, mixed $reportDate = null, ?string $reportTimeRange = null)
    {
        return OfficialReport::inKhmer(fn () => self::buildExcelDownload($records, $columnKeys, $reportDate, $reportTimeRange));
    }

    public static function downloadPdf(iterable $records, ?array $columnKeys = null, mixed $reportDate = null, ?string $reportTimeRange = null)
    {
        return OfficialReport::inKhmer(fn () => self::buildPdfDownload($records, $reportDate, $reportTimeRange));
    }

    protected static function buildExcelDownload(iterable $records, ?array $columnKeys = null, mixed $reportDate = null, ?string $reportTimeRange = null)
    {
        $path = storage_path('app/'.uniqid('payment-records-', true).'.xlsx');
        $records = collect($records);
        $columnKeys ??= array_keys(self::exportColumnDefinitions());

        self::writeXlsx($path, [
            self::reportSheet($records, $reportDate, $reportTimeRange),
            [
                'name' => 'Database Export',
                'rows' => self::cleanDataRows($records, $columnKeys),
            ],
        ]);

        return OfficialReport::excelDownload($path, __('payments.export.title'), 'payment-records');
    }

    protected static function buildPdfDownload(iterable $records, mixed $reportDate = null, ?string $reportTimeRange = null)
    {
        $records = collect($records);
        $rows = self::reportRows($records);

        return TablePdfExporter::download(
            'payment-records-',
            self::reportHeadings(),
            $rows,
            __('payments.export.title'),
            [],
            [
                'layout' => 'payment-records',
                'orientation' => 'P',
                'table_font_size' => '7pt',
                'subtitle' => self::reportSubtitle($reportDate, $reportTimeRange),
                'summary' => self::reportSummary($records),
                'summary_table' => self::paymentTypeSummaryTable($records),
                'footer_text' => __('payments.export.footer.handed_over_by'),
                'footer_column' => 6,
                'footer_span' => 6,
                'column_widths' => ['7mm', '18mm', '27mm', '12mm', '20mm', '21mm', '17mm', '14mm', '20mm', '21mm', '17mm'],
                'footer_date_parts' => self::reportFooterDateParts($reportDate),
                'footer_name' => self::exportingUserName(),
                'footer_receiver_text' => __('payments.export.footer.received_by'),
                'filename' => OfficialReport::filename(__('payments.export.title'), 'pdf'),
                'filename_fallback' => OfficialReport::filename(__('payments.export.title'), 'pdf', 'payment-records'),
            ],
        );
    }

    protected static function excelRows(iterable $records, ?array $columnKeys = null): array
    {
        $columnKeys ??= array_keys(self::exportColumnDefinitions());
        $rows = [self::excelHeadings($columnKeys)];
        $rowNumber = 1;

        foreach ($records as $record) {
            if (! $record instanceof Payment) {
                continue;
            }

            $rows[] = self::exportRow($record, $rowNumber++, $columnKeys);
        }

        return $rows;
    }

    protected static function cleanDataRows(iterable $records, array $columnKeys): array
    {
        $rows = [self::cleanDataHeadings($columnKeys)];
        $rowNumber = 1;

        foreach ($records as $record) {
            if (! $record instanceof Payment) {
                continue;
            }

            $rows[] = self::cleanDataRow($record, $rowNumber++, $columnKeys);
        }

        return $rows;
    }

    protected static function excelHeadings(array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['label'])
            ->values()
            ->all();
    }

    protected static function cleanDataHeadings(array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['field_key'])
            ->values()
            ->all();
    }

    protected static function exportRow(Payment $record, int $rowNumber, array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['value']($record, $rowNumber))
            ->values()
            ->all();
    }

    protected static function cleanDataRow(Payment $record, int $rowNumber, array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['clean']($record, $rowNumber))
            ->values()
            ->all();
    }

    protected static function summaryRow(iterable $records, array $columnKeys): array
    {
        $records = collect($records)
            ->filter(fn (mixed $record): bool => $record instanceof Payment);
        $totalUsd = (float) $records->sum(fn (Payment $record): float => (float) $record->amount_usd);
        $totalKhr = (float) $records->sum(fn (Payment $record): float => (float) $record->amount_kh);

        return collect($columnKeys)
            ->map(fn (string $columnKey): string => match ($columnKey) {
                'row_number' => __('payments.summary.total'),
                'amount_usd' => __('payments.summary.total_usd').': $'.number_format($totalUsd, 2),
                'amount_kh' => __('payments.summary.total_khr').': '.number_format($totalKhr, 2).' ៛',
                default => '',
            })
            ->values()
            ->all();
    }

    protected static function exportColumnDefinitions(): array
    {
        return [
            'row_number' => [
                'label' => __('payments.table.no'),
                'field_key' => 'row_number',
                'value' => fn (Payment $record, int $rowNumber): string => (string) $rowNumber,
                'clean' => fn (Payment $record, int $rowNumber): string => (string) $rowNumber,
            ],
            'candidate_id' => [
                'label' => __('candidate_entrance_statistics.student_id'),
                'field_key' => 'candidate_id',
                'value' => fn (Payment $record): string => self::candidateId($record),
                'clean' => fn (Payment $record): string => self::candidateId($record),
            ],
            'form.display_name' => [
                'label' => __('payments.table.form'),
                'field_key' => 'form_id',
                'value' => fn (Payment $record): string => $record->form?->display_name ?: $record->form?->name ?: '-',
                'clean' => fn (Payment $record): string => blank($record->form_id) ? '-' : (string) $record->form_id,
            ],
            'name_khmer' => [
                'label' => __('payments.table.name_khmer'),
                'field_key' => 'name_khmer',
                'value' => fn (Payment $record): string => self::khmerName($record),
                'clean' => fn (Payment $record): string => self::khmerName($record),
            ],
            'name_latin' => [
                'label' => __('payments.table.name_latin'),
                'field_key' => 'name_latin',
                'value' => fn (Payment $record): string => self::latinName($record),
                'clean' => fn (Payment $record): string => self::latinName($record),
            ],
            'gender' => [
                'label' => __('payments.table.gender'),
                'field_key' => 'gender',
                'value' => fn (Payment $record): string => self::genderLabel(self::entryValue($record, 'gender')),
                'clean' => fn (Payment $record): string => self::entryValue($record, 'gender'),
            ],
            'phone_number' => [
                'label' => __('payments.table.phone_number'),
                'field_key' => 'phone_number',
                'value' => fn (Payment $record): string => self::entryValue($record, 'phone_number', $record->user?->phone),
                'clean' => fn (Payment $record): string => self::entryValue($record, 'phone_number', $record->user?->phone),
            ],
            'date_of_birth' => [
                'label' => __('payments.table.date_of_birth'),
                'field_key' => 'date_of_birth',
                'value' => fn (Payment $record): string => self::dateOfBirth($record),
                'clean' => fn (Payment $record): string => self::dateOfBirth($record),
            ],
            'major' => [
                'label' => __('payments.table.major'),
                'field_key' => 'major',
                'value' => fn (Payment $record): string => self::major($record),
                'clean' => fn (Payment $record): string => self::major($record),
            ],
            'receipt_number' => [
                'label' => __('payments.table.receipt_number'),
                'field_key' => 'receipt_number',
                'value' => fn (Payment $record): string => blank($record->receipt_number) ? '-' : (string) $record->receipt_number,
                'clean' => fn (Payment $record): string => blank($record->receipt_number) ? '-' : (string) $record->receipt_number,
            ],
            'payment_slip_path' => [
                'label' => __('payments.table.payment_slip'),
                'field_key' => 'payment_slip_path',
                'value' => fn (Payment $record): string => filled($record->payment_slip_path) ? __('payments.actions.view_slip') : '-',
                'clean' => fn (Payment $record): string => blank($record->payment_slip_path) ? '-' : (string) $record->payment_slip_path,
            ],
            'status_payt' => [
                'label' => __('payments.table.status_payt'),
                'field_key' => 'status_payt',
                'value' => fn (Payment $record): string => self::paymentStatusLabel($record),
                'clean' => fn (Payment $record): string => blank($record->status_payt) ? '-' : (string) $record->status_payt,
            ],
            'payment_source' => [
                'label' => __('payments.table.payment_source'),
                'field_key' => 'payment_source',
                'value' => fn (Payment $record): string => $record->paymentSourceLabel(),
                'clean' => fn (Payment $record): string => strtolower((string) $record->status_payt) === 'paid'
                    ? ($record->paidViaAms() ? 'ams' : 'candidate')
                    : '-',
            ],
            'amount_usd' => [
                'label' => __('payments.table.amount_usd'),
                'field_key' => 'amount_usd',
                'value' => fn (Payment $record): string => blank($record->amount_usd) ? '-' : number_format((float) $record->amount_usd, 2).'$',
                'clean' => fn (Payment $record): string => blank($record->amount_usd) ? '-' : (string) $record->amount_usd,
            ],
            'amount_kh' => [
                'label' => __('payments.table.amount_kh'),
                'field_key' => 'amount_kh',
                'value' => fn (Payment $record): string => blank($record->amount_kh) ? '-' : number_format((float) $record->amount_kh, 2).' ៛',
                'clean' => fn (Payment $record): string => blank($record->amount_kh) ? '-' : (string) $record->amount_kh,
            ],
            'type_payment' => [
                'label' => __('payments.table.type_payment'),
                'field_key' => 'type_payment',
                'value' => fn (Payment $record): string => $record->payment_method_label,
                'clean' => fn (Payment $record): string => blank($record->type_payment) ? '-' : (string) $record->type_payment,
            ],
            'datetime_pay' => [
                'label' => __('payments.table.datetime_pay'),
                'field_key' => 'datetime_pay',
                'value' => fn (Payment $record): string => LocalizedDate::dayMonthYear($record->datetime_pay),
                'clean' => fn (Payment $record): string => blank($record->datetime_pay) ? '-' : (string) $record->datetime_pay,
            ],
            'received_by' => [
                'label' => __('payments.table.received_by'),
                'field_key' => 'received_by',
                'value' => fn (Payment $record): string => self::receiverName($record),
                'clean' => fn (Payment $record): string => blank($record->received_by) ? '-' : (string) $record->received_by,
            ],
        ];
    }

    protected static function writeXlsx(string $path, array $sheets): void
    {
        OfficialReport::writeXlsx($path, $sheets);
    }

    protected static function worksheetXml(array $rows, array $styledRows = [], array $options = []): string
    {
        return OfficialReport::worksheetXml($rows, $styledRows, $options);
    }

    protected static function stylesXml(): string
    {
        return OfficialReport::stylesXml();
    }

    protected static function columnName(int $index): string
    {
        return OfficialReport::columnName($index);
    }
}
