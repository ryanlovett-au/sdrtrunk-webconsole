<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Profile;
use App\Models\User;
use App\Notifications\EmailAddressChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user = User::factory()->create());

        $this->get('/settings/profile')->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $oldEmail = $user->email;

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors()->assertSet('current_password', '');
        Notification::assertSentOnDemand(EmailAddressChanged::class, fn (EmailAddressChanged $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === $oldEmail);

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_the_email_address_only_changes_with_the_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['name' => 'Before', 'email' => 'before@example.com']);
        $this->actingAs($user);

        foreach (['', 'wrong', 'wrong', 'wrong', 'wrong', 'password'] as $attempt => $password) {
            Livewire::test(Profile::class)
                ->set('name', 'After')
                ->set('email', 'after@example.com')
                ->set('current_password', $password)
                ->call('updateProfileInformation')
                ->assertHasErrors($attempt === 5 ? ['current_password' => 'Too many attempts. Try again in a minute.'] : 'current_password');
        }

        $user->refresh();
        $this->assertSame(['Before', 'before@example.com'], [$user->name, $user->email]);
        $this->assertNotNull($user->email_verified_at);
        Notification::assertNothingSent();
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }
}
