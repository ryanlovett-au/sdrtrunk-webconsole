<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_an_active_admin(): void
    {
        $this->artisan('users:create-admin', ['--name' => 'First Admin', '--email' => 'first@example.com'])
            ->expectsQuestion('Password', 'a-secure-password')
            ->assertSuccessful();

        $user = User::where('email', 'first@example.com')->firstOrFail();
        $this->assertTrue($user->isAdmin());
        $this->assertTrue($user->canSignIn());
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_command_rejects_a_duplicate_email(): void
    {
        $existing = User::factory()->create();

        $this->artisan('users:create-admin', ['--name' => 'Someone', '--email' => $existing->email])
            ->expectsQuestion('Password', 'a-secure-password')
            ->assertFailed();
    }
}
