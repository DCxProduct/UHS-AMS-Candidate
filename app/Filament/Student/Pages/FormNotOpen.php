<?php

namespace App\Filament\Student\Pages;

use App\Support\ClosingDateWorkflow;
use App\Support\NotOpenNotice;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

class FormNotOpen extends Page
{
    protected string $view = 'filament.student.pages.form-not-open';

    protected static ?string $slug = 'form-not-open/{form}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $formId;

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function mount(int|string $form): void
    {
        $this->formId = (int) $form;
        $customForm = $this->getCustomForm();

        if (CustomFormEntryResource::currentUserCanManageForms()
            || ! ClosingDateWorkflow::shouldShowNotOpenNotice($customForm->id)) {
            $this->redirect(CustomFormEntryResource::getUrl('index', [
                'tableFilters' => ['custom_form_id' => ['value' => $customForm->id]],
            ]));
        }
    }

    public function getCustomForm(): CustomForm
    {
        $form = CustomForm::query()->where('is_active', true)->findOrFail($this->formId);
        abort_unless(CustomFormEntryResource::canCurrentUserAccessForm($form), 403);

        return $form;
    }

    public function getTitle(): string
    {
        return isset($this->formId)
            ? NotOpenNotice::content($this->getCustomForm())['heading']
            : __('app.application_not_open_title');
    }

    protected function getViewData(): array
    {
        $form = $this->getCustomForm();

        return [
            'formName' => $form->display_name,
            'notice' => NotOpenNotice::content($form),
            'status' => ClosingDateWorkflow::checkByCustomFormId($form->id),
        ];
    }
}
