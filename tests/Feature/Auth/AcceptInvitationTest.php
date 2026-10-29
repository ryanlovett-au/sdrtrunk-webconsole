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
}
