<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Security;
use App\Models\User;
use App\Relay\RelayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        Features::passkeys([
            'confirmPassword' => true,
        ]);
    }

    public function test_security_settings_page_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'));

        $response->assertOk();

        $response->assertSee('Passkeys');
        $response->assertSee('No passkeys yet');
        $response->assertSee('Two-factor authentication');
        $response->assertSee('Enable 2FA');
    }

    public function test_security_settings_page_requires_password_confirmation_when_enabled(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_settings_page_renders_without_two_factor_when_feature_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertSee('Update password')
            ->assertDontSee('Manage your passkeys for passwordless sign-in')
            ->assertDontSee('Add a passkey to sign in without a password')
            ->assertDontSee('Two-factor authentication');
    }

    public function test_two_factor_authentication_disabled_when_confirmation_abandoned_between_requests(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->actingAs($user);

        $component = Livewire::test(Security::class);

        $component->assertSet('twoFactorEnabled', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
        ]);
    }

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $response = Livewire::test(Security::class)
            ->set('current_password', 'password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword');

        $response->assertHasNoErrors();

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $response = Livewire::test(Security::class)
            ->set('current_password', 'wrong-password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword');

        $response->assertHasErrors(['current_password']);
    }

    public function test_a_new_password_ends_other_sessions_and_consoles(): void
    {
        $user = User::factory()->create();
        $this->mock(RelayControl::class)->shouldReceive('disconnectUser')->twice()->withArgs(fn (User $changed): bool => $changed->is($user));

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertOk();
        $other = session()->all();
        $replay = function () use ($other): TestResponse {
            $this->app->make('auth')->forgetGuards();

            return $this->flushSession()->withSession($other)->get(route('dashboard'));
        };
        $replay()->assertOk();

        Livewire::test(Security::class)
            ->set('current_password', 'password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword')
            ->assertHasNoErrors();

        // This is what the other browser of the user does next
        $replay()->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post(route('password.update'), [
            'token' => app('auth.password')->broker()->createToken($user->refresh()),
            'email' => $user->email,
            'password' => 'newer-password',
            'password_confirmation' => 'newer-password',
        ])->assertSessionHasNoErrors();
    }

    public function test_the_actions_of_the_page_need_the_password_too(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create(['two_factor_secret' => encrypt('the-secret'), 'two_factor_recovery_codes' => encrypt('["code"]'), 'two_factor_confirmed_at' => now()]);

        $page = $this->actingAs($attacker)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))->assertOk()->getContent();
        preg_match('/wire:snapshot="([^"]*settings\.security[^"]*)"/', (string) $page, $match);
        $snapshot = html_entity_decode($match[1] ?? $this->fail('The page has no component'));
        $call = fn (string $method): TestResponse => $this->withHeader('X-Livewire', '1')->postJson(app('livewire')->getUpdateUri(), ['components' => [
            ['snapshot' => $snapshot, 'updates' => (object) [], 'calls' => [['path' => '', 'method' => $method, 'params' => []]]],
        ]]);

        // Another browser, where the password wasn't confirmed
        $this->flushSession()->actingAs($victim);
        $call('enable')->assertStatus(423);
        $call('disable')->assertStatus(423);
        $this->assertTrue($victim->refresh()->hasEnabledTwoFactorAuthentication());

        // With the password the action works, but the secret is never shown again
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->assertStringNotContainsString('the-secret', (string) $call('enable')->assertOk()->getContent());
        $call('disable')->assertOk();
        $this->assertFalse($victim->refresh()->hasEnabledTwoFactorAuthentication());
    }
}
