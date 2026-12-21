<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Livewire\Admin\Users;
use App\Models\User;
use App\Notifications\UserInvitation;
use App\Relay\RelayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class UsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_can_view_the_users_page(): void
    {
        $admin = User::factory()->admin()->create();
        $operator = User::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.users'))
            ->assertOk()
            ->assertSee($operator->email);
    }

    public function test_operators_cannot_view_the_users_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.users'))
            ->assertForbidden();
    }

    public function test_operators_cannot_call_admin_actions(): void
    {
        $target = User::factory()->create();

        $this->actingAs(User::factory()->create());

        Livewire::test(Users::class)->assertForbidden();

        $this->assertFalse($target->refresh()->isDisabled());
    }

    public function test_admin_can_invite_a_user(): void
    {
        Notification::fake();

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Users::class)
            ->set('name', 'New Operator')
            ->set('email', 'new@example.com')
            ->set('role', 'operator')
            ->call('invite')
            ->assertHasNoErrors();

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame(Role::Operator, $user->role);
        $this->assertTrue($user->isPending());
        Notification::assertSentTo($user, UserInvitation::class);
    }

    public function test_invite_requires_a_unique_email(): void
    {
        Notification::fake();

        $existing = User::factory()->create();

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Users::class)
            ->set('name', 'Someone')
            ->set('email', $existing->email)
            ->call('invite')
            ->assertHasErrors('email');

        Notification::assertNothingSent();
    }

    public function test_admin_can_resend_an_invitation(): void
    {
        Notification::fake();

        $pending = User::factory()->pending()->create();

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Users::class)->call('resendInvitation', $pending->id);

        Notification::assertSentTo($pending, UserInvitation::class);
    }

    public function test_admin_can_change_a_role(): void
    {
        $operator = User::factory()->create();

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Users::class)->call('setRole', $operator->id, 'admin');

        $this->assertTrue($operator->refresh()->isAdmin());
    }

    public function test_admin_cannot_change_their_own_role(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test(Users::class)->call('setRole', $admin->id, 'operator');

        $this->assertTrue($admin->refresh()->isAdmin());
    }

    public function test_admin_can_disable_and_enable_a_user(): void
    {
        $operator = User::factory()->create();
        $this->mock(RelayControl::class)->shouldReceive('disconnectUser')->once()->withArgs(fn (User $user): bool => $user->is($operator));

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Users::class)->call('disable', $operator->id);
        $this->assertTrue($operator->refresh()->isDisabled());

        Livewire::test(Users::class)->call('enable', $operator->id);
        $this->assertFalse($operator->refresh()->isDisabled());
    }

    public function test_admin_cannot_disable_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test(Users::class)->call('disable', $admin->id);

        $this->assertFalse($admin->refresh()->isDisabled());
    }

    public function test_last_active_admin_is_protected(): void
    {
        // A disabled admin does not count as an active admin.
        $actor = User::factory()->admin()->disabled()->create();
        $lastAdmin = User::factory()->admin()->create();

        $this->assertTrue($lastAdmin->isLastActiveAdmin());
        $this->assertFalse($actor->isLastActiveAdmin());

        $other = User::factory()->admin()->create();
        $this->assertFalse($lastAdmin->isLastActiveAdmin());
        $this->assertFalse($other->isLastActiveAdmin());
    }

    public function test_search_filters_users(): void
    {
        User::factory()->create(['name' => 'Alice Example']);
        User::factory()->create(['name' => 'Bob Example']);

        $this->actingAs(User::factory()->admin()->create(['name' => 'Zed Admin']));

        Livewire::test(Users::class)
            ->set('search', 'Alice')
            ->assertSee('Alice Example')
            ->assertDontSee('Bob Example');
    }
}
