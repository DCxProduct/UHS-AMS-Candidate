<?php

namespace App\Filament\Admin\Resources\PaymentStatusLists\Pages;

use App\Filament\Admin\Resources\PaymentStatusLists\PaymentStatusListResource;
use App\Filament\Admin\Resources\PaymentStatusLists\Tables\PaymentStatusListsTable;
use App\Support\AuditLogger;
use App\Support\FilamentActionPermissions;
use App\Support\PermanentMenuRecordDeletion;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListPaymentStatusLists extends ListRecords
{
    protected static string $resource = PaymentStatusListResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download_excel')
                ->label(__('payment_status_lists.download_excel'))
                ->color('success')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(PaymentStatusListResource::class, 'download_excel'))
                ->alpineClickHandler(<<<'JS'
                    const table = document.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.downloadExcelFromTableSelection(
                        tableData ? [...tableData.selectedRecords] : [],
                        tableData ? tableData.isTrackingDeselectedRecords : false,
                        tableData ? [...tableData.deselectedRecords] : [],
                    );
                JS)
                ->action(fn () => $this->downloadExcel()),
            Action::make('download_pdf')
                ->label(__('payment_status_lists.download_pdf'))
                ->color('success')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(PaymentStatusListResource::class, 'download_pdf'))
                ->alpineClickHandler(<<<'JS'
                    const table = document.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.downloadPdfFromTableSelection(
                        tableData ? [...tableData.selectedRecords] : [],
                        tableData ? tableData.isTrackingDeselectedRecords : false,
                        tableData ? [...tableData.deselectedRecords] : [],
                    );
                JS)
                ->action(fn () => $this->downloadPdf()),
            Action::make('clear_data')
                ->label(__('app.clear_data'))
                ->color('danger')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(PaymentStatusListResource::class, 'clear_data'))
                ->requiresConfirmation()
                ->modalHeading(__('app.clear_data'))
                ->modalDescription(__('payment_status_lists.clear_data_confirm'))
                ->modalSubmitActionLabel(__('app.clear_data'))
                ->modalCancelActionLabel(__('app.cancel'))
                ->alpineClickHandler(<<<'JS'
                    const table = $wire.$el.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);
                    if (!tableData) return;

                    $wire.mountAction('clear_data', {
                        selectedRecordKeys: [...tableData.selectedRecords],
                        isTrackingDeselectedRecords: tableData.isTrackingDeselectedRecords,
                        deselectedRecordKeys: [...tableData.deselectedRecords],
                    });
                JS)
                ->action(fn (array $arguments) => $this->clearDataFromTableSelection(
                    $arguments['selectedRecordKeys'] ?? [],
                    (bool) ($arguments['isTrackingDeselectedRecords'] ?? false),
                    $arguments['deselectedRecordKeys'] ?? [],
                )),
        ];
    }

    protected function downloadExcel()
    {
        return $this->downloadExcelFromTableSelection(
            $this->selectedTableRecords ?? [],
            $this->isTrackingDeselectedTableRecords,
            $this->deselectedTableRecords ?? [],
        );
    }

    protected function downloadPdf()
    {
        return $this->downloadPdfFromTableSelection(
            $this->selectedTableRecords ?? [],
            $this->isTrackingDeselectedTableRecords,
            $this->deselectedTableRecords ?? [],
        );
    }

    public function clearDataFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        FilamentActionPermissions::abortUnlessCanForResource(PaymentStatusListResource::class, 'clear_data');

        $query = $this->selectedOrFilteredQuery(
            $selectedRecordKeys,
            $isTrackingDeselectedRecords,
            $deselectedRecordKeys,
        );
        $count = PermanentMenuRecordDeletion::paymentStatusList($query);

        AuditLogger::log(
            action: 'cleared',
            description: 'Permanently deleted Payment Status List records ('.$count.' records)',
            metadata: ['module' => 'Payment Status List', 'permanent' => true, 'menu_only' => true],
        );

        $this->selectedTableRecords = [];
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;
        $this->flushCachedTableRecords();
        $this->dispatch('$refresh');
    }

    public function downloadExcelFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ) {
        FilamentActionPermissions::abortUnlessCanForResource(PaymentStatusListResource::class, 'download_excel');

        $records = $this->selectedOrFilteredQuery(
            $selectedRecordKeys,
            $isTrackingDeselectedRecords,
            $deselectedRecordKeys,
        )
            ->with(['creator', 'customForm'])
            ->get();

        AuditLogger::log(
            action: 'downloaded',
            description: 'Downloaded Payment Status List Excel ('.$records->count().' records)',
            metadata: ['module' => 'Payment Status List'],
        );

        return PaymentStatusListsTable::downloadExcel(
            $records,
            $this->visibleExportColumnKeys(),
        );
    }

    public function downloadPdfFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ) {
        FilamentActionPermissions::abortUnlessCanForResource(PaymentStatusListResource::class, 'download_pdf');

        $records = $this->selectedOrFilteredQuery(
            $selectedRecordKeys,
            $isTrackingDeselectedRecords,
            $deselectedRecordKeys,
        )
            ->with(['creator', 'customForm'])
            ->get();

        if ($records->isEmpty()) {
            Notification::make()
                ->title(__('payment_status_lists.no_records_to_export'))
                ->warning()
                ->send();

            return null;
        }

        AuditLogger::log(
            action: 'downloaded',
            description: 'Downloaded Payment Status List PDF ('.$records->count().' records)',
            metadata: ['module' => 'Payment Status List'],
        );

        return PaymentStatusListsTable::downloadPdf(
            $records,
            $this->visibleExportColumnKeys(),
        );
    }

    protected function selectedOrFilteredQuery(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ) {
        $hasExplicitSelection = $selectedRecordKeys !== [];
        $validKey = fn (mixed $key): bool => (is_int($key) || is_string($key))
            && ctype_digit((string) $key) && (int) $key > 0;
        $selectedRecordKeys = array_values(array_filter($selectedRecordKeys, $validKey));
        $deselectedRecordKeys = array_values(array_filter($deselectedRecordKeys, $validKey));

        $query = $this->getFilteredTableQuery();

        if ($isTrackingDeselectedRecords) {
            if (filled($deselectedRecordKeys)) {
                $query->whereKeyNot($deselectedRecordKeys);
            }

            return $query;
        }

        if ($hasExplicitSelection) {
            $query->whereKey($selectedRecordKeys);
        }

        return $query;
    }

    protected function visibleExportColumnKeys(): array
    {
        $keys = [];

        foreach ($this->tableColumns ?? [] as $item) {
            if (($item['type'] ?? null) === 'column' && ($item['isToggled'] ?? false)) {
                $keys[] = (string) $item['name'];

                continue;
            }

            if (($item['type'] ?? null) !== 'group') {
                continue;
            }

            foreach ($item['columns'] ?? [] as $column) {
                if ($column['isToggled'] ?? false) {
                    $keys[] = (string) $column['name'];
                }
            }
        }

        return $keys;
    }
}
