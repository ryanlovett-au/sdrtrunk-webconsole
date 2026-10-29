<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class CreateAdmin extends Command
{
    protected $signature = 'users:create-admin
                            {--name= : The administrator\'s name}
                            {--email= : The administrator\'s email address}';

    protected $description = 'Create an active administrator account (registration is disabled, so this creates the first one)';

    public function handle(): int
    {
        $name = $this->option('name') ?: text(label: 'Name', required: true);
        $email = $this->option('email') ?: text(label: 'Email', required: true);
        $password = password(label: 'Password', required: true);

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', Password::default()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => Role::Admin,
            'activated_at' => now(),
            'email_verified_at' => now(),
        ])->save();

        $this->info("Administrator {$user->email} created.");

        return self::SUCCESS;
    }
}
