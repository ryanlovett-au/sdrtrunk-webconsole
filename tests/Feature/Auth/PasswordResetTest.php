<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPassword;
use App\Providers\AppServiceProvider;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_the_link_goes_to_this_site_whatever_host_the_request_names(): void
    {
        Notification::fake();
        config(['app.url' => 'https://console.example.com']);
        $this->inProduction(fn () => (new AppServiceProvider($this->app))->boot());
        $user = User::factory()->create();

        $this->post('http://evil.example/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification): bool => str_starts_with($notification->toMail($user)->actionUrl, 'https://console.example.com/reset-password/'));
    }

    public function test_the_answer_does_not_tell_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $answers = [];

        // The second time for the same user is too soon for another email
        foreach ([$user->email, $user->email, 'nobody@example.com'] as $email) {
            $answers[] = $this->from(route('password.request'))->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))->assertSessionHasNoErrors()->getSession()->get('status');
        }

        $this->assertSame(['If that address has an account, we have emailed it a password reset link.'], array_unique($answers));
        Notification::assertCount(1);

        array_map(fn (): TestResponse => $this->post(route('password.email'), ['email' => 'nobody@example.com']), range(1, 2));
        $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertTooManyRequests();
        $this->travel(1)->minutes();
        $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertRedirect();
    }

    public function test_reset_tokens_can_not_be_guessed_quickly(): void
    {
        $guess = ['token' => 'x', 'email' => 'nobody@example.com', 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        array_map(fn (): TestResponse => $this->post(route('password.update'), $guess)->assertRedirect(), range(1, 10));

        $this->post(route('password.update'), $guess)->assertTooManyRequests();
        $this->get(route('login'))->assertOk();
    }

    public function test_requests_that_name_another_host_are_refused(): void
    {
        config(['app.url' => 'https://console.example.com']);

        $this->inProduction(function (): void {
            $this->get('https://evil.example/login')->assertBadRequest();
            $this->get('https://sub.console.example.com/login')->assertBadRequest();
            $this->get('https://console.example.com/login')->assertOk();
        });
    }

    /**
     * What production changes outside of the application is put back, for the tests after this one.
     */
    private function inProduction(Closure $callback): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        try {
            $callback();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
            Request::setTrustedHosts([]);
            DB::prohibitDestructiveCommands(false);
        }
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login', absolute: false));

            return true;
        });
    }
}
