<?php

namespace App\Filament\Pages\Auth;

use App\Models\AccountUser;
use App\Models\User;
use App\Support\LoginPortal;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\FilamentUser;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    public function mount(): void
    {
        parent::mount();

        if (Filament::auth()->check()) {
            $this->redirect('/dashboard', navigate: false);
        }
    }

    public function getTitle(): string|Htmlable
    {
        return $this->getHeading();
    }

    public function getHeading(): string|Htmlable
    {
        return __('login_portals.candidate_heading');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    protected function isSystemUserLogin(): bool
    {
        return false;
    }

    protected function loginIdentifierLabel(): string
    {
        return __('app.login_identifier');
    }

    protected function loginIdentifierPlaceholder(): string
    {
        return __('app.enter_login_identifier');
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label(__('app.sign_in'))
            ->submit('authenticate');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('login')
                    ->label($this->loginIdentifierLabel())
                    ->placeholder($this->loginIdentifierPlaceholder())
                    ->required()
                    ->autofocus()
                    ->autocomplete('username')
                    ->prefixIcon('heroicon-o-user-circle')
                    ->validationMessages([
                        'required' => __('app.login_required'),
                    ]),

                TextInput::make('password')
                    ->label(__('app.password'))
                    ->placeholder(__('app.enter_password'))
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('current-password')
                    ->prefixIcon('heroicon-o-lock-closed')
                    ->validationMessages([
                        'required' => __('app.password_required'),
                    ]),

                Checkbox::make('remember')
                    ->label(__('app.remember_me')),
            ])
            ->statePath('data');
    }

    public function authenticate(): ?LoginResponseContract
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            throw ValidationException::withMessages([
                'data.login' => __('app.too_many_login_attempts', [
                    'seconds' => $exception->secondsUntilAvailable,
                ]),
            ]);
        }

        $data = $this->form->getState();

        $login = trim((string) ($data['login'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $remember = (bool) ($data['remember'] ?? false);

        $normalizedLogin = Str::lower($login);
        $normalizedPhone = preg_replace('/[^0-9]/', '', $login);
        $isPhoneLogin = preg_match('/^[+0-9\\s().-]+$/', $login) === 1
            && strlen($normalizedPhone) >= 9;

        $matches = AccountUser::query()
            ->where(function ($query) use ($normalizedLogin, $normalizedPhone, $isPhoneLogin): void {
                $query
                    ->whereRaw('LOWER(username) = ?', [$normalizedLogin])
                    ->orWhereRaw('LOWER(email) = ?', [$normalizedLogin]);

                $query->orWhere(function ($student) use ($normalizedLogin): void {
                    $student->where('account_store', 'student')
                        ->whereRaw('LOWER(student_id) = ?', [$normalizedLogin]);
                });

                if ($isPhoneLogin) {
                    $query->orWhere('phone', $normalizedPhone);
                }
            })
            ->limit(2)->get();
        $user = $matches->count() === 1 ? $matches->first() : null;

        // Always perform one password check, including for unknown identifiers.
        $storedHash = $user?->password;
        $hasPassword = is_string($storedHash) && $storedHash !== '' && Hash::isHashed($storedHash);
        $passwordHash = $hasPassword ? $storedHash : '$2y$12$PlJMhRM2a9x9vkOCktrtWe4ekdqMUmlFQLr5kzG/3WR/nrr.rnTcS';
        $validPassword = Hash::check($password, $passwordHash) && $hasPassword;

        if (! $user || ! $validPassword) {
            throw ValidationException::withMessages([
                'data.login' => __('auth.failed'),
            ]);
        }

        if (LoginPortal::isSystemUser($user) !== $this->isSystemUserLogin()) {
            throw ValidationException::withMessages([
                'data.login' => __('auth.failed'),
            ]);
        }

        if (! (bool) $user->is_active) {
            throw ValidationException::withMessages([
                'data.login' => __('app.account_inactive'),
            ]);
        }

        $user->linkedSystemUser()?->syncLoginUser();
        $user->refresh();

        if (! in_array((string) $user->registration_type, ['admin', 'student'], true)) {
            throw ValidationException::withMessages([
                'data.login' => __('app.no_panel_permission'),
            ]);
        }

        if (
            $user instanceof FilamentUser
            && ! $user->canAccessPanel(Filament::getCurrentPanel())
        ) {
            throw ValidationException::withMessages([
                'data.login' => __('app.no_panel_permission'),
            ]);
        }

        Filament::auth()->login($user, $remember);

        session()->regenerate();

        $this->saveSelectedLocale($user);

        $this->redirect('/dashboard', navigate: false);

        return null;
    }

    protected function saveSelectedLocale(User $user): void
    {
        $locale = app()->getLocale();

        if (! in_array($locale, ['en', 'km'], true)) {
            return;
        }

        if (
            DatabaseSchema::hasTable('users')
            && DatabaseSchema::hasColumn('users', 'locale')
            && $user->locale !== $locale
        ) {
            $user->forceFill([
                'locale' => $locale,
            ])->saveQuietly();
        }
    }
}
