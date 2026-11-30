<?php

namespace App\Filament\Concerns;

use App\Support\AccountDataClear;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

trait InteractsWithAccountClearData
{
    protected function clearDataAction(): Action
    {
        return Action::make('clear_data')
            ->label(__('app.clear_data'))
            ->color('danger')
            ->icon('heroicon-o-trash')
            ->visible(fn (): bool => AccountDataClear::allowed(static::getResource(), 'clear_data'))
            ->authorize(fn (): bool => AccountDataClear::allowed(static::getResource(), 'clear_data'))
            ->requiresConfirmation()
            ->modalHeading(__('app.clear_data'))
            ->modalDescription(__('account_clear_data.confirm'))
            ->schema([
                Radio::make('deletion_mode')
                    ->label(__('account_clear_data.mode'))
                    ->options(['soft' => __('account_clear_data.soft'), 'hard' => __('account_clear_data.hard')])
                    ->descriptions(['soft' => __('account_clear_data.soft_help'), 'hard' => __('account_clear_data.hard_help')])
                    ->default('soft')->required()->rules([Rule::in(['soft', 'hard'])]),
            ])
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
            ->action(fn (array $data, array $arguments) => $this->clearDataFromTableSelection(
                $arguments['selectedRecordKeys'] ?? $this->selectedTableRecords,
                (bool) ($arguments['isTrackingDeselectedRecords'] ?? $this->isTrackingDeselectedTableRecords),
                $arguments['deselectedRecordKeys'] ?? $this->deselectedTableRecords,
                $data['deletion_mode'],
            ));
    }

    public function clearDataFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
        string $deletionMode = 'soft',
    ): void {
        abort_unless(AccountDataClear::allowed(static::getResource(), 'clear_data'), 403);
        Validator::make(['mode' => $deletionMode], ['mode' => ['required', Rule::in(['soft', 'hard'])]])->validate();
        $query = $this->getFilteredTableQuery();
        if ($isTrackingDeselectedRecords) {
            $query->whereKeyNot($deselectedRecordKeys);
        } elseif ($selectedRecordKeys !== []) {
            $query->whereKey($selectedRecordKeys);
        }
        $count = AccountDataClear::run(static::getResource(), $query, $deletionMode);
        $this->finishAccountDataAction($count, 'cleared');
    }

    public function restoreSelectedAccounts(array $keys): void
    {
        $count = AccountDataClear::run(static::getResource(), $this->getFilteredTableQuery()->whereKey($keys), 'restore');
        $this->finishAccountDataAction($count, 'restored');
    }

    private function finishAccountDataAction(int $count, string $message): void
    {
        $this->deselectAllTableRecords();
        $this->resetPage();
        $this->flushCachedTableRecords();
        Notification::make()->title(__('account_clear_data.'.$message, ['count' => $count]))->success()->send();
    }
}
