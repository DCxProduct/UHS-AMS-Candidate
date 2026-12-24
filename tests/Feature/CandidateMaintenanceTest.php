<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateMaintenanceSettings\CandidateMaintenanceSettingResource;
use App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages\EditCandidateMaintenance;
use App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages\ManageCandidateMaintenance;
use App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages\ViewCandidateMaintenance;
use App\Models\CandidateMaintenanceSetting;
use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CandidateMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        Filament::getPanel('app')->navigation(fn (NavigationBuilder $builder) => $builder->items([]));
        Http::fake();
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    private function setting(array $data = []): CandidateMaintenanceSetting
    {
        $setting = CandidateMaintenanceSetting::findOrFail(1);
        $setting->update(['enabled' => true, 'reopens_at' => now()->addHour(), ...$data]);

        return $setting->fresh();
    }

    private function account(string $type = 'admin'): User
    {
        return User::query()->create([
            'registration_type' => $type, 'name' => 'Maintenance test', 'username' => uniqid('maintenance'),
            'email' => uniqid().'@example.test', 'date_of_birth' => '2000-01-01',
            'password' => 'Password1!', 'is_active' => true,
        ])->fresh();
    }

    private function operator(array $actions): User
    {
        $role = Role::findOrCreate('maintenance-operator-'.md5(implode('|', $actions)), 'web');
        foreach ($actions as $action) {
            $role->givePermissionTo(Permission::findOrCreate($action.':CandidateMaintenanceSetting', 'web'));
        }
        $user = $this->account();
        $user->assignRole($role);
        $this->actingAs($user);
        session()->forget('password_hash_web');

        return $user;
    }

    private function snapshot(string $path): string
    {
        $response = $this->get($path)->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $match));

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function componentPayload(string $snapshot, array $updates = [], array $calls = []): array
    {
        return compact('snapshot', 'updates', 'calls');
    }

    private function update(array $components)
    {
        return $this->postJson(EndpointResolver::updatePath(), ['components' => $components], ['X-Livewire' => 'true']);
    }

    public function test_default_is_disabled_and_old_routes_still_work_without_changing_accounts(): void
    {
        $this->assertFalse(CandidateMaintenanceSetting::current()->enabled);
        $this->get('/login')->assertOk();
        $this->get('/register')->assertOk();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/candidate-maintenance')->assertRedirect('/login');
        $this->get('/candidate-maintenance/status')->assertExactJson(['active' => false]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_guest_candidate_routes_are_closed_but_staff_login_recovery_guides_and_assets_remain_available(): void
    {
        $setting = $this->setting();
        foreach (['/', '/login', '/register', '/dashboard', '/my-profile', '/guide-books'] as $path) {
            $this->get($path)->assertStatus(503)->assertSee($setting->title)
                ->assertHeader('Retry-After')->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
        }
        $this->get('/admin/login')->assertOk();
        $this->get('/forgot-password')->assertOk();
        $this->get('/system-guide-books')->assertOk();
        $this->get(EndpointResolver::scriptPath())->assertOk();
        $this->get('/language/en')->assertRedirect();
        $this->get('/up')->assertOk();
        $this->get('/candidate-maintenance/status')->assertExactJson(['active' => true]);
        $this->get('/candidate-maintenance')->assertStatus(503)->assertSee('data-countdown', false);
    }

    public function test_logged_in_candidates_cannot_post_or_continue_editing_and_their_data_is_unchanged(): void
    {
        $candidate = $this->account('student');
        $before = $candidate->getRawOriginal();
        $this->actingAs($candidate);
        Route::post('/maintenance-test-write', function () use ($candidate) {
            $candidate->update(['name' => 'Should not be saved']);

            return response('saved');
        })->middleware('web');
        $this->setting();
        $this->get('/dashboard')->assertStatus(503);
        $this->post('/maintenance-test-write')->assertStatus(503);
        $this->postJson('/maintenance-test-write')->assertStatus(503)->assertJsonPath('maintenance', true);
        $this->assertSame($before, $candidate->fresh()->getRawOriginal());
        $this->assertAuthenticatedAs($candidate);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_system_user_livewire_login_works_during_maintenance(): void
    {
        $staff = $this->account();
        $before = $staff->getRawOriginal();
        $this->setting();
        $snapshot = $this->snapshot('/admin/login');
        $response = $this->update([$this->componentPayload($snapshot, [
            'data.login' => $staff->email, 'data.password' => 'Password1!',
        ], [['path' => '', 'method' => 'authenticate', 'params' => []]])]);
        $response->assertOk()->assertJsonPath('components.0.effects.redirect', '/dashboard');
        $this->assertAuthenticatedAs($staff);
        $this->assertSame($before, $staff->fresh()->getRawOriginal());
        $this->get('/dashboard')->assertOk();
    }

    public function test_an_open_candidate_page_receives_the_maintenance_destination_when_polling_after_enable(): void
    {
        $candidate = $this->account('student');
        $before = $candidate->getRawOriginal();
        $this->actingAs($candidate);
        $snapshot = $this->snapshot('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('candidateMaintenanceRedirectRegistered', false);

        $this->setting(['reopens_at' => null]);
        $this->update([$this->componentPayload($snapshot)])
            ->assertStatus(503)
            ->assertJsonPath('maintenance', true)
            ->assertJsonPath('url', route('candidate-maintenance.show'));

        $this->assertSame($before, $candidate->fresh()->getRawOriginal());
        $this->assertAuthenticatedAs($candidate);
    }

    public function test_staff_login_rejects_candidate_credentials_and_wrong_passwords_during_maintenance(): void
    {
        $candidate = $this->account('student');
        $this->setting();
        $snapshot = $this->snapshot('/admin/login');
        $this->update([$this->componentPayload($snapshot, [
            'data.login' => $candidate->email, 'data.password' => 'Password1!',
        ], [['path' => '', 'method' => 'authenticate', 'params' => []]])])->assertOk();
        $this->assertGuest();
    }

    public function test_old_candidate_snapshots_forged_admin_names_and_mixed_livewire_batches_cannot_bypass_maintenance(): void
    {
        $candidateSnapshot = $this->snapshot('/login');
        $systemSnapshot = $this->snapshot('/admin/login');
        $this->setting();
        $this->update([$this->componentPayload($candidateSnapshot)])->assertStatus(503);
        $this->update([$this->componentPayload($systemSnapshot), $this->componentPayload($candidateSnapshot)])->assertStatus(503);
        $forged = json_decode($candidateSnapshot, true);
        $forged['memo']['name'] = json_decode($systemSnapshot, true)['memo']['name'];
        $this->withHeaders(['Referer' => url('/admin/login')])->update([$this->componentPayload(json_encode($forged))])->assertStatus(503);
        $this->update([$this->componentPayload('invalid json')])->assertStatus(503);
        $this->postJson(EndpointResolver::updatePath(), ['components' => []])->assertStatus(503);
        $this->assertGuest();
    }

    public function test_staff_and_existing_integrations_keep_their_workflows(): void
    {
        $staff = $this->operator(['ViewAny', 'Update']);
        $before = $staff->getRawOriginal();
        $this->setting();
        $this->get('/dashboard')->assertOk();
        Livewire::test(EditCandidateMaintenance::class, ['record' => 1])
            ->fillForm(['enabled' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse(CandidateMaintenanceSetting::current()->enabled);
        $this->assertSame($before, $staff->fresh()->getRawOriginal());
        $this->setting();
        Route::post('/api/maintenance-integration-test', fn () => response()->json(['ok' => true]))->middleware('api');
        $this->postJson('/api/maintenance-integration-test')->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_scheduled_reopening_and_manual_disable_restore_access_without_rewriting_settings(): void
    {
        $this->travelTo(now()->startOfMinute());
        $setting = $this->setting(['reopens_at' => now()->addMinutes(2)]);
        $before = $setting->getRawOriginal();
        $this->get('/login')->assertStatus(503);
        $this->travel(2)->minutes();
        $this->get('/candidate-maintenance/status')->assertExactJson(['active' => false]);
        $this->get('/login')->assertOk();
        $this->assertSame($before, $setting->fresh()->getRawOriginal());
        $setting = $this->setting(['reopens_at' => null]);
        $this->get('/login')->assertStatus(503)->assertDontSee('<strong data-countdown>', false);
        $setting->update(['enabled' => false]);
        $this->get('/login')->assertOk();
    }

    public function test_custom_html_is_isolated_and_never_executed_as_php_or_blade(): void
    {
        $setting = $this->setting([
            'title' => '<script>bad()</script>', 'message' => '<b>Message</b>',
            'html_code' => '<h1>{{maintenance.title}}</h1><p>{{maintenance.message}}</p><time>{{maintenance.reopens_at}}</time><?php echo "EXECUTED"; ?>@php throw new Exception("bad"); @endphp',
        ]);
        $this->get('/candidate-maintenance')->assertStatus(503)->assertSee('sandbox="allow-scripts"', false)
            ->assertSee(route('candidate-maintenance.html'), false)->assertDontSee('allow-same-origin');
        $this->get('/candidate-maintenance/html')->assertOk()
            ->assertSee('&lt;script&gt;bad()&lt;/script&gt;', false)
            ->assertSee('&lt;b&gt;Message&lt;/b&gt;', false)
            ->assertSee($setting->reopens_at->toIso8601String())
            ->assertSee('<?php echo "EXECUTED"; ?>', false)->assertSee('@php throw', false)
            ->assertHeader('Content-Security-Policy', "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline' https:; style-src 'unsafe-inline' https:; img-src https: data:; font-src https: data:; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
        $setting->update(['enabled' => false]);
        $this->get('/candidate-maintenance/html')->assertNotFound();
    }

    public function test_custom_page_does_not_duplicate_the_builtin_heading_message_or_manual_refresh_controls(): void
    {
        $setting = $this->setting(['reopens_at' => null, 'html_code' => '<html><body><h1>Custom launch page</h1></body></html>']);
        $before = $setting->getRawOriginal();
        $this->get('/candidate-maintenance')->assertStatus(503)
            ->assertSee('class="maintenance-custom-page"', false)
            ->assertSee('id="custom-page"', false)
            ->assertDontSee('<div class="custom-toolbar"', false)
            ->assertDontSee('<h1>'.$setting->title.'</h1>', false)
            ->assertDontSee(__('candidate_maintenance.manual'))
            ->assertDontSee('id="refresh"', false);
        $this->get('/candidate-maintenance/html')->assertOk()->assertSee('<h1>Custom launch page</h1>', false);
        $this->assertSame($before, $setting->fresh()->getRawOriginal());
        $this->operator(['ViewAny']);
        $this->get('/candidate-maintenance/preview')->assertOk()
            ->assertSee(__('candidate_maintenance.preview_notice'))
            ->assertDontSee(__('candidate_maintenance.manual'));
    }

    public function test_custom_page_keeps_the_scheduled_countdown_and_builtin_page_still_has_its_content(): void
    {
        $setting = $this->setting(['html_code' => '<h1>Custom launch page</h1>']);
        $this->get('/candidate-maintenance')->assertStatus(503)
            ->assertSee('<div class="custom-toolbar"', false)
            ->assertSee('<strong data-countdown>', false)
            ->assertDontSee('id="refresh"', false)
            ->assertDontSee('<span>'.$setting->title.'</span>', false)
            ->assertDontSee(__('candidate_maintenance.manual'));
        $setting->update(['html_code' => null, 'reopens_at' => null]);
        $this->get('/candidate-maintenance')->assertStatus(503)
            ->assertSee('<h1>'.$setting->title.'</h1>', false)
            ->assertSee(__('candidate_maintenance.manual'))
            ->assertDontSee('id="refresh"', false)
            ->assertDontSee('id="custom-page"', false);
    }

    public function test_management_permissions_allow_only_authorized_staff_to_read_and_update(): void
    {
        $this->operator(['ViewAny']);
        Livewire::test(ManageCandidateMaintenance::class)->assertRedirect(CandidateMaintenanceSettingResource::getUrl('view', ['record' => 1]));
        Livewire::test(ViewCandidateMaintenance::class, ['record' => 1])->assertOk()->assertActionHidden('edit');
        Livewire::test(EditCandidateMaintenance::class, ['record' => 1])->assertForbidden();
        $this->get('/candidate-maintenance/preview')->assertOk()->assertSee(__('candidate_maintenance.preview_notice'));
        $this->assertFalse(CandidateMaintenanceSetting::current()->enabled);
        $this->operator([]);
        Livewire::test(ManageCandidateMaintenance::class)->assertForbidden();
        $this->get('/candidate-maintenance/preview')->assertForbidden();
        $this->get('/candidate-maintenance/preview-html')->assertForbidden();
        $user = $this->operator(['ViewAny', 'Update']);
        $user->update(['registration_type' => 'student']);
        $this->assertFalse(CandidateMaintenanceSettingResource::canViewAny());
        Livewire::test(EditCandidateMaintenance::class, ['record' => 1])->assertForbidden();
        $this->get('/candidate-maintenance/preview')->assertForbidden();
    }

    public function test_authorized_staff_can_save_preview_and_upload_html_without_enabling_maintenance(): void
    {
        $this->operator(['ViewAny', 'Update']);
        $before = CandidateMaintenanceSetting::current();
        Livewire::test(ManageCandidateMaintenance::class)->assertRedirect(CandidateMaintenanceSettingResource::getUrl('edit', ['record' => 1]));
        $page = Livewire::test(EditCandidateMaintenance::class, ['record' => 1])->assertActionDoesNotExist('sample')
            ->assertFormFieldDoesNotExist('title')->assertFormFieldDoesNotExist('message');
        $page->fillForm(['html_upload' => UploadedFile::fake()->createWithContent('waiting.html', '<!doctype html><h1>Imported HTML</h1>')])
            ->call('save')->assertHasNoFormErrors();
        $this->assertStringContainsString('Imported HTML', CandidateMaintenanceSetting::current()->html_code);
        $this->get('/candidate-maintenance/preview-html')->assertOk()->assertSee('Imported HTML');
        $this->assertFalse(CandidateMaintenanceSetting::current()->enabled);
        $this->assertSame($before->title, CandidateMaintenanceSetting::current()->title);
        $this->assertSame($before->message, CandidateMaintenanceSetting::current()->message);
        $this->assertDatabaseCount('candidate_maintenance_settings', 1);
    }

    public function test_draft_preview_uses_unsaved_changes_and_cleared_time_without_changing_the_live_page(): void
    {
        $setting = $this->setting(['title' => 'Saved title', 'message' => 'Saved message', 'html_code' => '<h1>Saved HTML</h1>']);
        $before = $setting->getRawOriginal();
        $this->operator(['ViewAny', 'Update']);
        $page = Livewire::test(EditCandidateMaintenance::class, ['record' => 1])
            ->fillForm(['reopens_at' => null, 'html_code' => '<h1>Draft HTML</h1><p>{{maintenance.title}}: {{maintenance.message}}</p>'])
            ->mountAction('preview')->assertHasNoErrors();
        $html = $page->get('previewHtml');
        $this->assertStringContainsString(e('<h1>Draft HTML</h1>'), $html);
        $this->assertStringContainsString(e('<p>Saved title: Saved message</p>'), $html);
        $this->assertStringContainsString('sandbox="allow-scripts"', $html);
        $this->assertStringContainsString('Content-Security-Policy', $html);
        $this->assertStringNotContainsString('Saved HTML', $html);
        $this->assertStringNotContainsString('<strong data-countdown>', $html);
        $this->assertStringNotContainsString(route('candidate-maintenance.preview-html'), $html);
        $this->assertSame($before, $setting->fresh()->getRawOriginal());
        $this->get('/candidate-maintenance')->assertStatus(503)->assertSee('<strong data-countdown>', false);
        $this->get('/candidate-maintenance/html')->assertOk()->assertSee('Saved HTML');
        $page->call('unmountAction')->call('save')->assertHasNoFormErrors();
        $this->assertNull($setting->fresh()->reopens_at);
        $this->assertSame('Saved title', $setting->fresh()->title);
        $this->assertSame('Saved message', $setting->fresh()->message);
    }

    public function test_previewing_an_unsaved_enabled_setting_never_turns_on_maintenance_and_respects_cambodia_time(): void
    {
        config(['app.timezone' => 'UTC']);
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->beforeApplicationDestroyed(static fn () => date_default_timezone_set($originalTimezone));
        $this->travelTo(CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC'));
        $before = CandidateMaintenanceSetting::current()->getRawOriginal();
        $this->operator(['ViewAny', 'Update']);
        $page = Livewire::test(EditCandidateMaintenance::class, ['record' => 1])
            ->set('data.enabled', true)->set('data.reopens_at', '2026-12-12 15:20:00')
            ->mountAction('preview')->assertHasNoErrors();
        $html = $page->get('previewHtml');
        $this->assertStringContainsString('<strong data-countdown>', $html);
        $this->assertStringContainsString('const initialSeconds = 30000;', $html);
        $this->assertStringContainsString('const preview = true;', $html);
        $this->assertSame($before, CandidateMaintenanceSetting::current()->getRawOriginal());
        $this->get('/candidate-maintenance/status')->assertExactJson(['active' => false]);
        $this->get('/login')->assertRedirect('/dashboard');
    }

    public function test_generated_draft_preview_markup_cannot_be_replaced_by_client_state(): void
    {
        $this->operator(['ViewAny', 'Update']);
        $page = Livewire::test(EditCandidateMaintenance::class, ['record' => 1]);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('previewHtml', '<script>untrusted()</script>');
    }

    public function test_validation_rejects_past_reopening_dates_and_oversized_html(): void
    {
        $this->operator(['ViewAny', 'Update']);
        $before = CandidateMaintenanceSetting::current()->getRawOriginal();
        Livewire::test(EditCandidateMaintenance::class, ['record' => 1])
            ->fillForm(['enabled' => true, 'reopens_at' => now()->subDay()->format('Y-m-d H:i:s')])
            ->call('save')->assertHasFormErrors(['reopens_at' => 'after']);
        Livewire::test(EditCandidateMaintenance::class, ['record' => 1])
            ->fillForm(['html_code' => str_repeat('a', 524289)])->call('save')->assertHasFormErrors(['html_code' => 'max']);
        $this->assertSame($before, CandidateMaintenanceSetting::current()->getRawOriginal());
    }

    public function test_migration_is_repeatable_disabled_by_default_and_does_not_change_old_role_grants_or_accounts(): void
    {
        $this->operator([]);
        $before = User::query()->get()->toArray();
        $grants = DB::table('role_has_permissions')->get()->toArray();
        $setting = $this->setting(['html_code' => '<h1>Keep content</h1>']);
        $original = $setting->getRawOriginal();
        $migration = require database_path('migrations/2026_12_10_000002_create_candidate_maintenance_settings.php');
        $migration->up();
        $migration->up();
        $this->assertSame($original, $setting->fresh()->getRawOriginal());
        $this->assertSame($before, User::query()->get()->toArray());
        $this->assertEquals($grants, DB::table('role_has_permissions')->get()->toArray());
        $this->assertDatabaseCount('candidate_maintenance_settings', 1);
        $entity = FilamentShield::getResources()[CandidateMaintenanceSettingResource::class];
        $this->assertEqualsCanonicalizing(['ViewAny:CandidateMaintenanceSetting', 'Update:CandidateMaintenanceSetting'], array_keys(RoleResource::getResourcePermissionOptions($entity)));
        $this->assertFalse(CandidateMaintenanceSettingResource::canCreate());
        $this->assertFalse(CandidateMaintenanceSettingResource::canDelete($setting));
    }

    public function test_missing_settings_table_keeps_existing_login_available(): void
    {
        Schema::drop('candidate_maintenance_settings');
        $this->get('/login')->assertOk();
        $this->get('/candidate-maintenance/status')->assertExactJson(['active' => false]);
    }
}
