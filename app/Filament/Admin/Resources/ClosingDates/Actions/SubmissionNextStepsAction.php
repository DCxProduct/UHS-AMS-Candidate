<?php

namespace App\Filament\Admin\Resources\ClosingDates\Actions;

use App\Filament\Admin\Resources\ClosingDates\ClosingDateResource;
use App\Models\ClosingDate;
use App\Support\AuditLogger;
use App\Support\FilamentActionPermissions;
use App\Support\SubmissionNextSteps;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SubmissionNextStepsAction
{
    public static function make(): Action
    {
        return Action::make('submission_next_steps')
            ->label(__('submission_next_steps.settings'))
            ->icon('heroicon-o-document-text')
            ->visible(fn (ClosingDate $record): bool => FilamentActionPermissions::canForResource(ClosingDateResource::class, 'update')
                && (bool) $record->customForm?->is_active)
            ->modalHeading(__('submission_next_steps.settings'))
            ->modalSubmitActionLabel(__('app.save'))
            ->fillForm(fn (ClosingDate $record): array => [
                ...SubmissionNextSteps::withDefaults($record->customForm?->submission_next_steps ?? []),
                'custom_form_id' => $record->custom_form_id,
                'is_active' => (bool) ($record->customForm?->submission_next_steps['is_active'] ?? true),
            ])
            ->schema([
                Select::make('custom_form_id')
                    ->label(__('candidate_submit_popup_settings.fields.form'))
                    ->options(fn (): array => CustomForm::query()->where('is_active', true)->orderBy('display_order')->orderBy('id')->get()
                        ->mapWithKeys(fn (CustomForm $form): array => [$form->id => $form->display_name])->all())
                    ->required()
                    ->rules([Rule::exists('custom_forms', 'id')->whereNull('deleted_at')->where('is_active', true)])
                    ->searchable()
                    ->disabled()
                    ->dehydrated()
                    ->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $settings = SubmissionNextSteps::withDefaults(
                            CustomForm::query()->where('is_active', true)->find($state)?->submission_next_steps ?? []
                        );
                        $set('is_active', (bool) ($settings['is_active'] ?? true));
                        foreach (['heading_en', 'heading_km', 'title_en', 'title_km', 'message_en', 'message_km', 'continue_label_en', 'continue_label_km'] as $field) {
                            $set($field, $settings[$field] ?? null);
                        }
                    }),
                Grid::make(['default' => 2])
                    ->schema([
                        TextInput::make('heading_en')
                            ->label(__('submission_next_steps.heading_en'))
                            ->placeholder(__('submission_next_steps.submitted'))
                            ->maxLength(255),
                        TextInput::make('heading_km')
                            ->label(__('submission_next_steps.heading_km'))
                            ->placeholder(__('submission_next_steps.submitted'))
                            ->maxLength(255),
                        TextInput::make('title_en')
                            ->label(__('candidate_submit_popup_settings.fields.title_en'))
                            ->placeholder(__('submission_next_steps.title'))
                            ->maxLength(255),
                        TextInput::make('title_km')
                            ->label(__('candidate_submit_popup_settings.fields.title_km'))
                            ->placeholder(__('submission_next_steps.title'))
                            ->maxLength(255),
                        Textarea::make('message_en')
                            ->label(__('submission_next_steps.message_en'))
                            ->rows(5)->maxLength(10000),
                        Textarea::make('message_km')
                            ->label(__('submission_next_steps.message_km'))
                            ->rows(5)->maxLength(10000),
                        TextInput::make('continue_label_en')
                            ->label(__('submission_next_steps.continue_label_en'))
                            ->placeholder(__('submission_next_steps.continue'))
                            ->maxLength(100),
                        TextInput::make('continue_label_km')
                            ->label(__('submission_next_steps.continue_label_km'))
                            ->placeholder(__('submission_next_steps.continue'))
                            ->maxLength(100),
                    ]),
                Toggle::make('is_active')
                    ->label(__('submission_next_steps.enabled'))
                    ->default(true),
            ])
            ->action(function (array $data, ClosingDate $record): void {
                FilamentActionPermissions::abortUnlessCanForResource(ClosingDateResource::class, 'update');
                $settings = Arr::only($data, ['is_active', 'heading_en', 'heading_km', 'title_en', 'title_km', 'message_en', 'message_km', 'continue_label_en', 'continue_label_km']);
                $formId = $record->fresh()?->custom_form_id;
                abort_unless($formId, 404);
                $form = SubmissionNextSteps::updateSettings($formId, $settings);
                $settings = $form->submission_next_steps;
                AuditLogger::log(
                    action: 'updated',
                    auditable: $form,
                    newValues: ['submission_next_steps' => $settings],
                    description: 'Updated candidate next steps after submission',
                    metadata: ['module' => 'Closing Dates'],
                );
                Notification::make()->title(__('submission_next_steps.saved'))->success()->send();
            });
    }
}
