<?php

namespace App\Livewire\Auth;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts::auth')]
#[Title('Accept invitation')]
class AcceptInvitation extends Component
{
    use PasswordValidationRules;

    #[Locked]
    public string $token = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * Mount the component.
     */
    public function mount(string $token): void
    {
        $this->token = $token;
        $this->email = (string) request()->query('email', '');
    }

    /**
     * Set the user's password, activate the account and sign them in.
     */
    public function accept(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
            'password' => $this->passwordRules(),
        ]);

        /** @var PasswordBroker $broker */
        $broker = Password::broker('invitations');

        $accepted = null;

        $status = $broker->reset([
            'email' => $this->email,
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
            'token' => $this->token,
        ], function (User $user, string $password) use (&$accepted): void {
            $user->forceFill([
                'password' => $password,
                'activated_at' => $user->activated_at ?? now(),
                'email_verified_at' => $user->email_verified_at ?? now(),
                'remember_token' => Str::random(60),
            ])->save();

            $accepted = $user;
        });

        if ($status !== PasswordBroker::PASSWORD_RESET || ! $accepted instanceof User) {
            $this->addError('email', __('This invitation link is invalid or has expired. Ask an administrator to send a new one.'));

            return;
        }

        if ($accepted->isDisabled()) {
            $this->addError('email', __('This account has been disabled.'));

            return;
        }

        Auth::login($accepted);
        session()->regenerate();

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}
