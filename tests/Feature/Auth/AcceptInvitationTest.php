<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\AcceptInvitation;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class AcceptInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function invitationToken(User $user): string
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('invitations');

        return $broker->createToken($user);
    }

    public function test_invitation_screen_can_be_rendered(): void
    {
        $user = User::factory()->pending()->create();

        $this->get(route('invitation.accept', ['token' => $this->invitationToken($user), 'email' => $user->email]))
            ->assertOk()
            ->assertSee($user->email);
    }

    public function test_user_can_accept_an_invitation(): void
    {
        $user = User::factory()->pending()->create();

        Livewire::withQueryParams(['email' => $user->email])
            ->test(AcceptInvitation::class, ['token' => $this->invitationToken($user)])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $user->refresh();
        $this->assertTrue(Hash::check('new-password', $user->password));
        $this->assertNotNull($user->activated_at);
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $user = User::factory()->pending()->create();

        Livewire::withQueryParams(['email' => $user->email])
            ->test(AcceptInvitation::class, ['token' => 'not-a-real-token'])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasErrors('email');

        $this->assertTrue($user->refresh()->isPending());
        $this->assertGuest();
    }

    public function test_invitation_expires_after_seven_days(): void
    {
        $user = User::factory()->pending()->create();
        $token = $this->invitationToken($user);

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        Livewire::withQueryParams(['email' => $user->email])
            ->test(AcceptInvitation::class, ['token' => $token])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasErrors('email');
    }

    public function test_disabled_user_is_not_signed_in(): void
    {
        $user = User::factory()->pending()->disabled()->create();

        Livewire::withQueryParams(['email' => $user->email])
            ->test(AcceptInvitation::class, ['token' => $this->invitationToken($user)])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_password_reset_token_is_no_invitation(): void
    {
        foreach ([User::factory()->create(), User::factory()->pending()->create()] as $user) {
            $this->assertRefused($user, app('auth.password')->broker('users')->createToken($user));
        }
    }

    public function test_an_account_that_is_in_use_can_not_be_invited(): void
    {
        $user = User::factory()->create();

        $this->assertRefused($user, $this->invitationToken($user));
    }

    public function test_tokens_can_not_be_guessed_quickly(): void
    {
        $component = Livewire::test(AcceptInvitation::class, ['token' => 'guess'])->set('email', 'nobody@example.com')->set('password', 'new-password')->set('password_confirmation', 'new-password');
        array_map(fn () => $component->call('accept')->assertHasErrors(['email' => 'This invitation link is invalid or has expired. Ask an administrator to send a new one.']), range(1, 10));

        $component->call('accept')->assertHasErrors(['email' => 'Too many attempts. Try again in a minute.']);
    }

    private function assertRefused(User $user, string $token): void
    {
        $password = $user->password;

        Livewire::withQueryParams(['email' => $user->email])
            ->test(AcceptInvitation::class, ['token' => $token])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasErrors('email');

        $this->assertSame($password, $user->refresh()->password);
        $this->assertGuest();
    }

    public function test_an_invitation_that_was_sent_before_it_had_a_table_of_its_own_still_works(): void
    {
        $migration = require database_path('migrations/2026_12_24_000003_create_invitation_tokens_table.php');
        $migration->down();
        $pending = User::factory()->pending()->create();
        $active = User::factory()->create();
        $token = app('auth.password')->broker('users')->createToken($pending);
        app('auth.password')->broker('users')->createToken($active);
        $migration->up();

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $active->email]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $pending->email]);
        $this->assertDatabaseCount('invitation_tokens', 1);

        Livewire::withQueryParams(['email' => $pending->email])
            ->test(AcceptInvitation::class, ['token' => $token])
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('accept')
            ->assertHasNoErrors();
    }
}
