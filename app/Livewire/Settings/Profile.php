<?php

namespace App\Livewire\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Notifications\EmailAddressChanged;
use Flux\Flux;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Profile settings')]
class Profile extends Component
{
    use PasswordValidationRules, ProfileValidationRules;

    public string $name = '';

    public string $email = '';

    /** Only asked for when the email address changes */
    public string $current_password = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     *
     * Whoever has the email address can reset the password, so changing it takes the password.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate($this->profileRules($user->id));

        $oldEmail = $user->email;

        if ($validated['email'] !== $oldEmail) {
            $this->checkPassword();
            $user->email_verified_at = null;
        }

        $user->fill($validated)->save();

        if ($user->wasChanged('email')) {
            Notification::route('mail', $oldEmail)->notify(new EmailAddressChanged);
        }

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * @throws ValidationException
     */
    private function checkPassword(): void
    {
        $key = 'change-email:'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['current_password' => __('Too many attempts. Try again in a minute.')]);
        }

        RateLimiter::hit($key);

        try {
            $this->validate(['current_password' => $this->currentPasswordRules()]);
        } finally {
            $this->reset('current_password');
        }

        RateLimiter::clear($key);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        if (! RateLimiter::attempt('verification-email:'.$user->id, 3, fn (): bool => true)) {
            Flux::toast(variant: 'warning', text: __('An email was sent already. Wait a minute before asking for another.'));

            return;
        }

        $user->sendEmailVerificationNotification();

        Flux::toast(text: __('A new verification link has been sent to your email address.'));
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        $user = Auth::user();

        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }
}
