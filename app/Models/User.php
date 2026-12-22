<?php

namespace App\Models;

use App\Enums\Role;
use App\Notifications\ResetPassword;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $disabled_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property array<string, mixed>|null $console_settings on computers
 * @property array<string, mixed>|null $console_phone_settings on phones, null until a phone changes one
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'console_settings', 'console_phone_settings'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'activated_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'console_settings' => 'array',
            'console_phone_settings' => 'array',
        ];
    }

    /**
     * How the console is set on the operator's computers, or on their phones. Phones start with the settings of the
     * computers, and keep their own from the first change.
     *
     * @return array<string, mixed>|null
     */
    public function consoleSettings(bool $phone): ?array
    {
        return $phone ? ($this->console_phone_settings ?? $this->console_settings) : $this->console_settings;
    }

    /**
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPassword($token));
    }

    /**
     * @return HasMany<ConsoleLayout, $this>
     */
    public function consoleLayouts(): HasMany
    {
        return $this->hasMany(ConsoleLayout::class);
    }

    /**
     * Indicates if the user is an administrator.
     */
    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /**
     * Indicates if the user has not yet accepted their invitation.
     */
    public function isPending(): bool
    {
        return $this->activated_at === null;
    }

    /**
     * Indicates if an administrator has disabled the user.
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Indicates if the user may sign in: invitation accepted and not disabled.
     */
    public function canSignIn(): bool
    {
        return ! $this->isPending() && ! $this->isDisabled();
    }

    /**
     * Indicates if the user is the only administrator who can still sign in, so must keep the admin role and must
     * not be disabled.
     */
    public function isLastActiveAdmin(): bool
    {
        if (! $this->isAdmin() || ! $this->canSignIn()) {
            return false;
        }

        return ! static::query()
            ->where('role', Role::Admin)
            ->whereNotNull('activated_at')
            ->whereNull('disabled_at')
            ->whereKeyNot($this->getKey())
            ->exists();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
