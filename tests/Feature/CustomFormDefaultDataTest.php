<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\StudentDynamicFormSchema;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Schemas\CustomFormEntryForm;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomForms\Pages\EditCustomForm;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomForms\RelationManagers\FieldsRelationManager;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormField;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class CustomFormDefaultDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
    }

    public function test_locked_default_is_shown_and_submitted_by_both_form_renderers(): void
    {
        foreach (['entry', 'student'] as $renderer) {
            $page = Livewire::test(DefaultDataFormFixture::class, ['renderer' => $renderer])
                ->assertSet('data.gender', 'male')
                ->assertSee('Male');
            $field = array_values($page->instance()->form->getFlatFields())[0];
            $this->assertTrue($field->isDisabled());
            $page->set('data.gender', 'female')->call('submit')
                ->assertSet('submitted.gender', 'male');
        }
    }

    public function test_unlocked_default_can_be_changed_and_keeps_existing_data(): void
    {
        foreach (['entry', 'student'] as $renderer) {
            $page = Livewire::test(DefaultDataFormFixture::class, ['renderer' => $renderer, 'locked' => false])
                ->assertSet('data.gender', 'male');
            $this->assertFalse(array_values($page->instance()->form->getFlatFields())[0]->isDisabled());
            $page->set('data.gender', 'female')->call('submit')->assertSet('submitted.gender', 'female');
            Livewire::test(DefaultDataFormFixture::class, ['renderer' => $renderer, 'locked' => false, 'existing' => ['gender' => 'female']])
                ->assertSet('data.gender', 'female');
        }
    }

    public function test_custom_bilingual_defaults_display_the_label_and_submit_the_value(): void
    {
        $choices = ['custom_m' => ['en' => 'Custom male label', 'km' => 'ស្លាកភេទប្រុស']];

        foreach (['en' => 'Custom male label', 'km' => 'ស្លាកភេទប្រុស'] as $locale => $label) {
            app()->setLocale($locale);
            foreach (['entry', 'student'] as $renderer) {
                $page = Livewire::test(DefaultDataFormFixture::class, [
                    'renderer' => $renderer, 'value' => 'custom_m', 'choices' => $choices,
                ]);
                $field = array_values($page->instance()->form->getFlatFields())[0];
                $this->assertSame($label, $field->getOptionLabel(), $renderer.' '.$locale);
                $page->call('submit')->assertSet('submitted.gender', 'custom_m');
            }
        }
    }

    public function test_no_default_leaves_existing_fields_editable_and_zero_is_a_valid_default(): void
    {
        foreach (['entry', 'student'] as $renderer) {
            $page = Livewire::test(DefaultDataFormFixture::class, ['renderer' => $renderer, 'value' => '']);
            $this->assertFalse(array_values($page->instance()->form->getFlatFields())[0]->isDisabled());
            $page->set('data.gender', 'female')->call('submit')->assertSet('submitted.gender', 'female');

            Livewire::test(DefaultDataFormFixture::class, ['renderer' => $renderer, 'type' => 'boolean', 'value' => '0'])
                ->assertSet('data.gender', false)->call('submit')->assertSet('submitted.gender', false);
        }
    }

    public function test_builder_saves_and_reopens_a_locked_choice_default(): void
    {
        $user = User::query()->create(['name' => 'default-data-admin', 'username' => 'default-data-admin', 'password' => 'password', 'date_of_birth' => '2000-01-01', 'is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);
        $form = CustomForm::query()->create(['name' => 'Default data form', 'slug' => 'default-data-form', 'is_active' => true]);

        Livewire::test(FieldsRelationManager::class, ['ownerRecord' => $form, 'pageClass' => EditCustomForm::class])
            ->callTableAction('create', data: [
                'name' => 'gender', 'type' => 'select_dropdown', 'label_en' => 'Gender', 'label_km' => 'ភេទ',
                'choice_rows' => [
                    ['key' => 'male', 'label_en' => 'Male', 'label_km' => 'ប្រុស'],
                    ['key' => 'female', 'label_en' => 'Female', 'label_km' => 'ស្រី'],
                ],
                'options' => ['default_value' => 'male', 'is_default_value_locked' => true],
            ])
            ->assertHasNoTableActionErrors();

        $field = $form->fields()->sole();
        $this->assertSame('male', $field->options['default_value']);
        $this->assertTrue($field->options['is_default_value_locked']);
        Livewire::test(FieldsRelationManager::class, ['ownerRecord' => $form, 'pageClass' => EditCustomForm::class])
            ->mountTableAction('edit', $field)
            ->assertTableActionDataSet(['options.default_value' => 'male', 'options.is_default_value_locked' => true]);
    }
}

class DefaultDataFormFixture extends Component implements HasForms
{
    use InteractsWithForms;

    public array $data = [];

    public array $submitted = [];

    public string $renderer = 'entry';

    public bool $locked = true;

    public mixed $value = 'male';

    public string $type = 'select_dropdown';

    public array $choices = ['male' => 'Male', 'female' => 'Female'];

    public function mount(string $renderer = 'entry', bool $locked = true, mixed $value = 'male', string $type = 'select_dropdown', array $existing = [], array $choices = []): void
    {
        $this->renderer = $renderer;
        $this->locked = $locked;
        $this->value = $value;
        $this->type = $type;
        if ($choices) {
            $this->choices = $choices;
        }
        $this->form->fill($renderer === 'entry' ? ['data' => $existing] : $existing);
    }

    public function form(Schema $schema): Schema
    {
        $field = new CustomFormField([
            'name' => 'gender', 'label' => 'Gender', 'type' => $this->type,
            'options' => ['choices' => $this->choices, 'default_value' => $this->value, 'is_default_value_locked' => $this->locked],
        ]);

        if ($this->renderer === 'entry') {
            return $schema->components((new ReflectionMethod(CustomFormEntryForm::class, 'getFields'))->invoke(null, collect([$field])));
        }

        return $schema->statePath('data')->components([
            (new ReflectionMethod(StudentDynamicFormSchema::class, 'makeComponent'))->invoke(new StudentDynamicFormSchema, $field, collect()),
        ]);
    }

    public function submit(): void
    {
        $state = $this->form->getState();
        $this->submitted = $this->renderer === 'entry' ? $state['data'] : $state;
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
