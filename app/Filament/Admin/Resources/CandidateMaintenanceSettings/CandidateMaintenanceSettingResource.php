<?php

namespace App\Filament\Admin\Resources\CandidateMaintenanceSettings;

use App\Filament\Forms\Components\MaintenanceDateTimePicker;
use App\Models\CandidateMaintenanceSetting;
use App\Models\User;
use App\Support\LoginPortal;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CandidateMaintenanceSettingResource extends Resource
{
    protected static ?string $model = CandidateMaintenanceSetting::class;

    protected static ?string $slug = 'maintenance-settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?int $navigationSort = 56;

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.groups.settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('candidate_maintenance.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('candidate_maintenance.navigation');
    }

    public static function getPluralModelLabel(): string
    {
        return static::getModelLabel();
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof User && LoginPortal::isSystemUser($user) && parent::canViewAny();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereKey(1);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('candidate_maintenance.navigation'))
                ->columns(1)->columnSpanFull()->schema([
                    MaintenanceDateTimePicker::make('reopens_at')->label(__('candidate_maintenance.reopens_at'))
                        ->native(false)->prefixIcon('heroicon-o-calendar-days')
                        ->timezone('Asia/Phnom_Penh')->seconds(false)->displayFormat('d-m-Y h:i A')
                        ->placeholder('DD-MM-YYYY hh:mm AM/PM')->firstDayOfWeek(1)
                        ->rule('after:now', fn (Get $get): bool => (bool) $get('enabled')),
                    Toggle::make('enabled')->label(__('candidate_maintenance.enabled'))->live(),
                    Textarea::make('html_code')->label(__('candidate_maintenance.html_code'))->rows(16)
                        ->maxLength(524288)->extraInputAttributes(['style' => 'font-family: monospace; direction: ltr;']),
                    FileUpload::make('html_upload')->label(__('candidate_maintenance.upload'))
                        ->acceptedFileTypes(['text/html'])->maxSize(512)->storeFiles(false)->dehydrated(false)
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if ($state instanceof TemporaryUploadedFile && $state->getSize() <= 524288
                                && $state->getMimeType() === 'text/html') {
                                $set('html_code', $state->get());
                            }
                        }),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCandidateMaintenance::route('/'),
            'view' => Pages\ViewCandidateMaintenance::route('/{record}'),
            'edit' => Pages\EditCandidateMaintenance::route('/{record}/edit'),
        ];
    }
}
