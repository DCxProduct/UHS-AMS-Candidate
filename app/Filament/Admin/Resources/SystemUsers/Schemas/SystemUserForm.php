<?php

namespace App\Filament\Admin\Resources\SystemUsers\Schemas;

use App\Models\SystemUser;
use App\Support\UserTypeOptions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;

class SystemUserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('system_users.sections.system_user_information'))
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'md' => 2,
                        ])
                            ->schema([
                                TextInput::make('first_name_kh')
                                    ->label(__('system_users.fields.first_name_kh'))
                                    ->maxLength(75)
                                    ->placeholder(__('system_users.placeholders.first_name_kh'))
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state) ? null : trim((string) $state)),

                                TextInput::make('last_name_kh')
                                    ->label(__('system_users.fields.last_name_kh'))
                                    ->maxLength(75)
                                    ->placeholder(__('system_users.placeholders.last_name_kh'))
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state) ? null : trim((string) $state)),

                                TextInput::make('first_name_latin')
                                    ->label(__('system_users.fields.first_name_latin'))
                                    ->maxLength(75)
                                    ->placeholder(__('system_users.placeholders.first_name_latin'))
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state) ? null : mb_strtoupper(trim((string) $state))),

                                TextInput::make('last_name_latin')
                                    ->label(__('system_users.fields.last_name_latin'))
                                    ->maxLength(75)
                                    ->placeholder(__('system_users.placeholders.last_name_latin'))
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state) ? null : mb_strtoupper(trim((string) $state))),

                                TextInput::make('email')
                                    ->label(__('system_users.fields.email'))
                                    ->email()
                                    ->nullable()
                                    ->maxLength(150)
                                    ->unique(SystemUser::class, 'email', ignoreRecord: true)
                                    ->placeholder(__('system_users.placeholders.email'))
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state) ? null : trim((string) $state)),

                                TextInput::make('phone')
                                    ->label(__('system_users.fields.phone'))
                                    ->tel()
                                    ->required()
                                    ->minLength(9)
                                    ->maxLength(10)
                                    ->unique(SystemUser::class, 'phone', ignoreRecord: true)
                                    ->placeholder(__('system_users.placeholders.phone'))
                                    ->rules([
                                        'required',
                                        'regex:/^[0-9]{9,10}$/',
                                    ])
                                    ->validationMessages([
                                        'required' => __('system_users.validation.phone_required'),
                                        'regex' => __('system_users.validation.phone_regex'),
                                        'min' => __('system_users.validation.phone_min'),
                                        'max' => __('system_users.validation.phone_max'),
                                    ])
                                    ->extraInputAttributes([
                                        'inputmode' => 'numeric',
                                        'oninput' => "this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10)",
                                    ])
                                    ->dehydrateStateUsing(fn ($state): ?string => blank($state)
                                        ? null
                                        : preg_replace('/[^0-9]/', '', (string) $state)
                                    ),

                                Select::make('candidate_type')
                                    ->label(__('system_users.fields.candidate_type'))
                                    ->options(fn (): array => UserTypeOptions::systemOptions())
                                    ->getOptionLabelUsing(fn (string $value): string => UserTypeOptions::formatLabel($value))
                                    ->required()
                                    ->native(false)
                                    ->searchable()
                                    ->placeholder(__('system_users.placeholders.candidate_type'))
                                    ->validationMessages([
                                        'required' => __('system_users.validation.candidate_type_required'),
                                    ]),

                                TextInput::make('password')
                                    ->label(__('system_users.fields.password'))
                                    ->password()
                                    ->revealable()
                                    ->required(fn (string $operation): bool => $operation === 'create')
                                    ->confirmed()
                                    ->dehydrated(fn ($state): bool => filled($state))
                                    ->dehydrateStateUsing(fn ($state): ?string => filled($state) ? Hash::make($state) : null)
                                    ->maxLength(255)
                                    ->placeholder(fn (string $operation): string => $operation === 'create'
                                        ? __('system_users.placeholders.password_create')
                                        : __('system_users.placeholders.password_edit')
                                    ),

                                TextInput::make('password_confirmation')
                                    ->label(__('system_users.fields.password_confirmation'))
                                    ->password()
                                    ->revealable()
                                    ->required(fn (string $operation): bool => $operation === 'create')
                                    ->dehydrated(false)
                                    ->maxLength(255)
                                    ->placeholder(fn (string $operation): string => $operation === 'create'
                                        ? __('system_users.placeholders.password_confirmation_create')
                                        : __('system_users.placeholders.password_confirmation_edit')
                                    ),

                                FileUpload::make('avatar')
                                    ->label(__('system_users.fields.avatar'))
                                    ->placeholder(__('system_users.placeholders.choose_image'))
                                    ->image()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->imageEditor()
                                    ->disk('public')
                                    ->directory('system-users/avatars')
                                    ->visibility('public')
                                    ->maxSize(2048)
                                    ->columnSpanFull(),

                                Toggle::make('is_active')
                                    ->label(__('system_users.fields.is_active'))
                                    ->disabled(fn (?SystemUser $record): bool => $record !== null
                                        && ($record->is(auth()->user()) || $record->findLinkedLoginUser()?->is(auth()->user())))
                                    ->default(true)
                                    ->required(),
                            ]),
                    ]),
            ]);
    }
}
