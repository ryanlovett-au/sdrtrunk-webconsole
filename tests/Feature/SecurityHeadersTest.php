<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_say_what_they_may_do(): void
    {
        // Scripts of pages in earlier tests stay in the same process, unlike requests on a server
        Livewire::flushState();
        config(['app.url' => 'https://console.example.com', 'relay.public_url' => null]);

        $response = $this->get('https://localhost/login')->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeaderMissing('Content-Security-Policy');
        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString("connect-src 'self' wss://console.example.com;", $policy);
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $policy, $nonce));

        // Every script in the page has it
        preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $scripts);
        $this->assertNotEmpty($scripts[0]);
        array_map(fn (string $script) => $this->assertStringContainsString('nonce="'.$nonce[1].'"', $script), $scripts[0]);

        config(['app.csp_enforced' => true]);
        $this->actingAs(User::factory()->create())->get('http://localhost/dashboard')->assertHeader('Content-Security-Policy')->assertHeaderMissing('Strict-Transport-Security');
    }
}
