<?php

namespace App\Actions\Users;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\UserInvitation;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class InviteUser
{
    /**
     * Create a pending user and email them an invitation to set their password.
     */
    public function create(string $name, string $email, Role $role): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'password' => Str::random(64),
        ])->save();

        $this->send($user);

        return $user;
    }

    /**
     * Email a new invitation to a pending user. Any earlier invitation link stops working.
     */
    public function send(User $user): void
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('invitations');

        $user->notify(new UserInvitation($broker->createToken($user)));
    }
}
