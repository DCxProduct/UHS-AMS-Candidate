<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\SystemUserLogin;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class SeparateLoginPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::fake();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    public function test_both_login_pages_are_public_and_have_distinct_audiences(): void
    {
        $this->get('/login')->assertOk()->assertSee('Candidate sign in');
        $this->get('/admin/login')->assertOk()->assertSee('System user sign in')
            ->assertSee('const registerUrl = "";', false);
        $this->assertSame(SystemUserLogin::class, app('router')->getRoutes()->getByName('filament.app.auth.system-login')->getActionName());
    }

    public function test_staff_credentials_are_rejected_on_candidate_login_without_modifying_the_account(): void
    {
        $staff = $this->account('admin');
        $before = $staff->getRawOriginal();
        Livewire::test(Login::class)->fillForm(['login' => $staff->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
        $this->assertSame($before, $staff->fresh()->getRawOriginal());
    }

    public function test_protected_admin_routes_send_guests_to_the_system_login(): void
    {
        $this->get('/admin/custom-form-entries/1/pdf-review')->assertRedirect('/admin/login');
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_candidate_credentials_are_rejected_on_system_login_without_modifying_the_account(): void
    {
        $candidate = $this->account('student');
        $before = $candidate->getRawOriginal();
        Livewire::test(SystemUserLogin::class)->fillForm(['login' => $candidate->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
        $this->assertSame($before, $candidate->fresh()->getRawOriginal());
    }

    public function test_system_login_preserves_credentials_roles_and_existing_dashboard(): void
    {
        $staff = SystemUser::query()->create([
            'name' => 'Registrar', 'username' => 'registrar-login', 'email' => 'registrar@example.test',
            'password' => 'Password1!', 'is_active' => true, 'roles' => ['registrar'], 'phone' => '099876543',
        ]);
        $staff->syncLoginUser();
        $user = User::where('username', 'registrar-login')->firstOrFail();
        $password = $user->getRawOriginal('password');
        $roles = $user->getRoleNames()->all();
        $count = User::count();
        foreach ([$staff->username, $staff->email, '099 876 543'] as $identifier) {
            Livewire::test(SystemUserLogin::class)->fillForm(['login' => $identifier, 'password' => 'Password1!', 'remember' => true])
                ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/dashboard');
            $this->assertAuthenticatedAs($user);
            $this->assertSame($password, $user->fresh()->getRawOriginal('password'));
            $this->assertSame($roles, $user->fresh()->getRoleNames()->all());
            $this->assertSame($count, User::count());
            $this->assertNotEmpty($user->fresh()->getRememberToken());
            Auth::logout();
        }
    }

    public function test_legacy_staff_with_student_registration_type_use_system_login(): void
    {
        $staff = $this->account('student');
        $staff->assignRole(Role::findOrCreate('registrar', 'web'));
        Livewire::test(Login::class)->fillForm(['login' => $staff->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
        Livewire::test(SystemUserLogin::class)->fillForm(['login' => $staff->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);
    }

    public function test_legacy_candidate_linked_to_system_users_keeps_candidate_login(): void
    {
        $legacy = SystemUser::query()->create([
            'name' => 'Legacy candidate', 'username' => 'legacy-candidate', 'email' => 'legacy@example.test',
            'password' => 'Password1!', 'is_active' => true, 'roles' => ['candidate'],
        ]);
        $legacy->syncLoginUser();
        $user = User::where('username', 'legacy-candidate')->firstOrFail();
        $this->assertSame('student', $user->registration_type);
        Livewire::test(Login::class)->fillForm(['login' => $user->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_password_disabled_accounts_and_tampered_portal_state_cannot_sign_in(): void
    {
        $staff = $this->account('admin');
        Livewire::test(SystemUserLogin::class)->fillForm(['login' => $staff->email, 'password' => 'WrongPassword!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
        Livewire::test(Login::class)->set('data.system_login', true)
            ->fillForm(['login' => $staff->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
        $staff->update(['is_active' => false]);
        Livewire::test(SystemUserLogin::class)->fillForm(['login' => $staff->email, 'password' => 'Password1!'])
            ->call('authenticate')->assertHasFormErrors(['login']);
        $this->assertGuest();
    }

    public function test_logout_returns_each_account_to_its_own_login_page(): void
    {
        foreach (['admin' => '/admin/login', 'student' => '/login'] as $type => $url) {
            $user = $this->account($type);
            $this->actingAs($user)->post('/logout')->assertRedirect($url);
            $this->assertGuest();
        }
    }

    private function account(string $type): User
    {
        return User::query()->create([
            'registration_type' => $type, 'name' => $type.' Account', 'username' => $type.'-login',
            'email' => $type.'@example.test', 'date_of_birth' => '2000-01-01',
            'password' => 'Password1!', 'is_active' => true, 'locale' => 'en',
        ])->fresh();
    }
}
