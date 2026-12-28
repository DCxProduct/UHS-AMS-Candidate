<?php

namespace App\Filament\Admin\Resources\SystemUsers\Pages;

use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\SystemUser;
use App\Services\SystemUserSpreadsheetService;
use App\Support\FilamentActionPermissions;
use App\Support\NotificationLanguage;
use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListSystemUsers extends ListRecords
{
    protected static string $resource = SystemUserResource::class;

    public function mount(): void
    {
        SystemUser::syncStaffLoginUsers();

        parent::mount();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('import_excel')
                ->label(__('system_users.actions.import_excel'))
                ->color('success')
                ->authorize(fn (): bool => SystemUserResource::canCreate()
                    && FilamentActionPermissions::canForResource(SystemUserResource::class, 'import_excel'))
                ->modalDescription(__('system_users.import.help'))
                ->schema([
                    FileUpload::make('file')
                        ->label(__('system_users.import.file'))
                        ->required()
                        ->storeFiles(false)
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                        ->rules(['extensions:xlsx,csv'])
                        ->maxSize(10240),
                ])
                ->action(function (array $data): void {
                    try {
                        $file = $data['file'] ?? null;
                        if (! $file instanceof UploadedFile) {
                            throw ValidationException::withMessages(['file' => __('candidate_statistics_import.errors.cannot_read')]);
                        }
                        $count = app(SystemUserSpreadsheetService::class)->import($file);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionSchema()->getStatePath().'.file' => collect($exception->errors())->flatten()->all(),
                        ]);
                    }
                    $this->resetTable();
                    Notification::make()
                        ->title(NotificationLanguage::trans('system_users.notifications.imported', ['count' => $count]))
                        ->success()->send();
                }),
            Actions\Action::make('download_excel')
                ->label(__('system_users.actions.export_excel'))
                ->color('success')
                ->authorize(fn (): bool => FilamentActionPermissions::canForResource(SystemUserResource::class, 'download_excel'))
                ->alpineClickHandler(<<<'JS'
                    const table = $el.closest('[wire\\:id]')?.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.mountAction('download_excel', {
                        selectedRecordKeys: tableData ? [...tableData.selectedRecords] : [],
                        isTrackingDeselectedRecords: tableData ? tableData.isTrackingDeselectedRecords : false,
                        deselectedRecordKeys: tableData ? [...tableData.deselectedRecords] : [],
                    });
                JS)
                ->action(fn (array $arguments) => $this->downloadExcelFromTableSelection(
                    $arguments['selectedRecordKeys'] ?? $this->selectedTableRecords,
                    (bool) ($arguments['isTrackingDeselectedRecords'] ?? $this->isTrackingDeselectedTableRecords),
                    $arguments['deselectedRecordKeys'] ?? $this->deselectedTableRecords,
                )),
            Actions\CreateAction::make()
                ->label(__('system_users.actions.new')),
        ];
    }

    public function downloadExcelFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): BinaryFileResponse {
        abort_unless(SystemUserResource::canAccess(), 403);
        FilamentActionPermissions::abortUnlessCanForResource(SystemUserResource::class, 'download_excel');

        $query = $this->getFilteredSortedTableQuery();
        if ($isTrackingDeselectedRecords) {
            $query->whereKeyNot(self::validRecordKeys($deselectedRecordKeys));
        } elseif ($selectedRecordKeys !== []) {
            $query->whereKey(self::validRecordKeys($selectedRecordKeys));
        }

        return app(SystemUserSpreadsheetService::class)->download($query->get());
    }

    private static function validRecordKeys(array $keys): array
    {
        return array_values(array_filter($keys, fn (mixed $key): bool => (is_int($key) || is_string($key))
            && ctype_digit((string) $key) && (int) $key > 0));
    }
}
