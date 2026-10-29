<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        // A reset link proves the user owns the address, so it also completes a pending invitation.
        $user->forceFill([
            'password' => $input['password'],
            'activated_at' => $user->activated_at ?? now(),
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();
    }
}
