<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_address_can_not_try_many_accounts(): void
    {
        foreach (range(1, 20) as $number) {
            $this->post(route('login.store'), ['email' => "user{$number}@example.com", 'password' => 'guess'])->assertRedirect();
        }

        $this->post(route('login.store'), ['email' => 'user21@example.com', 'password' => 'guess'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->post(route('login.store'), ['email' => 'user21@example.com', 'password' => 'guess'])->assertRedirect();
    }

    public function test_the_second_factor_takes_few_guesses_in_all(): void
    {
        $user = User::factory()->create(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt('["code"]'), 'two_factor_confirmed_at' => now()]);

        foreach (range(1, 21) as $guess) {
            // More slowly than the limit for each minute
            $this->travel(15)->seconds();
            $response = $this->withSession(['login.id' => $user->id])->post(route('two-factor.login.store'), ['code' => '000000']);
            $guess <= 20 ? $response->assertRedirect() : $response->assertTooManyRequests();
        }
    }
}
