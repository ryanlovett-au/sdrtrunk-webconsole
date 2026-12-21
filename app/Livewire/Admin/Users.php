<?php

namespace App\Livewire\Admin;

use App\Actions\Users\InviteUser;
use App\Enums\Role;
use App\Models\User;
use App\Relay\RelayControl;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Users')]
class Users extends Component
{
    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $role = 'operator';

    /**
     * Every request to this component, including actions, requires the admin role.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    /**
     * Users matching the search, by name.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function users(): Collection
    {
        return User::query()
            ->when($this->search !== '', function ($query) {
                $query->where(fn ($query) => $query
                    ->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('email', 'like', '%'.$this->search.'%'));
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * Create a user and email them an invitation.
     */
    public function invite(InviteUser $inviteUser): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $inviteUser->create($validated['name'], $validated['email'], Role::from($validated['role']));

        $this->reset('name', 'email', 'role');
        Flux::modal('invite-user')->close();
        Flux::toast(variant: 'success', text: __('Invitation sent to :email.', ['email' => $validated['email']]));
    }

    /**
     * Email a pending user a new invitation link.
     */
    public function resendInvitation(int $userId, InviteUser $inviteUser): void
    {
        $user = User::findOrFail($userId);

        if (! $user->isPending()) {
            return;
        }

        $inviteUser->send($user);

        Flux::toast(variant: 'success', text: __('Invitation sent to :email.', ['email' => $user->email]));
    }

    /**
     * Change a user's role.
     */
    public function setRole(int $userId, string $role): void
    {
        $user = User::findOrFail($userId);
        $newRole = Role::from($role);

        if ($user->role === $newRole) {
            return;
        }

        if ($this->isCurrentUser($user)) {
            Flux::toast(variant: 'danger', text: __('You cannot change your own role.'));

            return;
        }

        if ($user->isLastActiveAdmin()) {
            Flux::toast(variant: 'danger', text: __('At least one active admin is required.'));

            return;
        }

        $user->forceFill(['role' => $newRole])->save();

        Flux::toast(variant: 'success', text: __(':name is now :role.', ['name' => $user->name, 'role' => $newRole->label()]));
    }

    /**
     * Disable a user. Their console is disconnected, they are signed out on their next request and cannot sign in.
     */
    public function disable(int $userId, RelayControl $relay): void
    {
        $user = User::findOrFail($userId);

        if ($this->isCurrentUser($user)) {
            Flux::toast(variant: 'danger', text: __('You cannot disable your own account.'));

            return;
        }

        if ($user->isLastActiveAdmin()) {
            Flux::toast(variant: 'danger', text: __('At least one active admin is required.'));

            return;
        }

        $user->forceFill(['disabled_at' => now()])->save();
        $relay->disconnectUser($user);

        Flux::toast(variant: 'success', text: __(':name has been disabled.', ['name' => $user->name]));
    }

    /**
     * Re-enable a disabled user.
     */
    public function enable(int $userId): void
    {
        $user = User::findOrFail($userId);

        $user->forceFill(['disabled_at' => null])->save();

        Flux::toast(variant: 'success', text: __(':name has been enabled.', ['name' => $user->name]));
    }

    /**
     * Indicates if the user is the signed in administrator.
     */
    protected function isCurrentUser(User $user): bool
    {
        return $user->is(Auth::user());
    }
}
