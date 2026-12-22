<?php

namespace Tests\Feature\Admin;

use App\Jobs\SyncDirectory;
use App\Livewire\Admin\Instances;
use App\Models\Instance;
use App\Models\Talkgroup;
use App\Models\User;
use App\Relay\RelayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class InstancesTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $relay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->relay = $this->mock(RelayControl::class, fn (MockInterface $mock) => $mock->shouldReceive('isRunning')->andReturn(true)->byDefault());
    }

    public function test_only_admins_can_use_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.instances'))->assertForbidden();
        Livewire::test(Instances::class)->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.instances'))->assertOk()->assertSee('No sdrtrunk yet');
    }

    public function test_a_tested_instance_is_added_with_its_token_encrypted(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->once();
        Http::fake([
            'http://10.0.0.5:8080/api/v1/system' => Http::response(['version' => 'nightly']),
            'http://10.0.0.5:8080/api/v1/aliases*' => Http::response(['items' => [], 'nextCursor' => null]),
        ]);

        Livewire::test(Instances::class)
            ->call('add')
            ->set('name', 'Home')
            ->set('url', 'http://10.0.0.5:8080/')
            ->set('token', 'the-secret-token')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('testError', null)
            ->assertSet('token', '')
            ->assertSee('Home')
            ->assertDontSee('the-secret-token');

        $instance = Instance::sole();
        $this->assertSame('http://10.0.0.5:8080', $instance->url);
        $this->assertSame('the-secret-token', $instance->api_token);
        $this->assertStringNotContainsString('the-secret-token', DB::table('instances')->value('api_token'));
    }

    public function test_a_failed_test_is_explained_and_can_be_overridden(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->once();
        Http::fake(['*' => Http::response(['title' => 'Password change required'], 403)]);

        $component = Livewire::test(Instances::class)
            ->call('add')
            ->set('name', 'Home')
            ->set('url', 'http://10.0.0.5:8080')
            ->set('token', 'secret')
            ->call('save')
            ->assertSee('temporary password');

        $this->assertSame(0, Instance::count());

        $component->call('save', true);
        $this->assertSame(1, Instance::count());
    }

    public function test_the_address_must_be_a_web_address_without_a_path(): void
    {
        $this->actingAsAdmin();

        foreach (['ftp://10.0.0.5', '10.0.0.5:8080', 'http://10.0.0.5:8080/api/v1', 'http://user:pass@10.0.0.5'] as $url) {
            Livewire::test(Instances::class)
                ->set('name', 'Home')
                ->set('url', $url)
                ->set('token', 'secret')
                ->call('save')
                ->assertHasErrors('url');
        }
    }

    public function test_editing_keeps_the_token_when_it_is_left_empty(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->once();
        $instance = Instance::factory()->create(['api_token' => 'original']);

        Livewire::test(Instances::class)
            ->call('edit', $instance->id)
            ->assertSet('token', '')
            ->set('name', 'Renamed')
            ->call('save', true)
            ->assertHasNoErrors();

        $instance->refresh();
        $this->assertSame('Renamed', $instance->name);
        $this->assertSame('original', $instance->api_token);
    }

    public function test_the_stored_token_is_not_sent_to_another_address(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->once();
        Http::fake();
        $instance = Instance::factory()->create(['url' => 'http://10.0.0.5:8080', 'api_token' => 'original']);

        $component = Livewire::test(Instances::class)->call('edit', $instance->id)->set('url', 'http://10.0.0.6:8080');
        $component->call('save')->assertHasErrors('token')->assertSee('Enter the token again, because the address changed.');
        $component->call('save', true)->assertHasErrors('token');
        Http::assertNothingSent();
        $this->assertSame('http://10.0.0.5:8080', $instance->refresh()->url);

        $component->set('token', 'new')->call('save', true)->assertHasNoErrors();
        $this->assertSame(['http://10.0.0.6:8080', 'new'], [$instance->refresh()->url, $instance->api_token]);
    }

    public function test_a_radio_system_is_spelled_as_it_already_is(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->twice();
        Instance::factory()->create(['radio_system' => 'GRN']);
        $instance = Instance::factory()->create();

        Livewire::test(Instances::class)
            ->assertSee('GRN')
            ->call('edit', $instance->id)
            ->set('radioSystem', ' grn ')
            ->call('save', true)
            ->assertHasNoErrors();

        $this->assertSame('GRN', $instance->refresh()->radio_system);

        Livewire::test(Instances::class)
            ->call('edit', $instance->id)
            ->assertSet('radioSystem', 'GRN')
            ->set('radioSystem', '')
            ->call('save', true);

        $this->assertNull($instance->refresh()->radio_system);
    }

    public function test_an_instance_can_be_disabled_synced_and_removed(): void
    {
        Bus::fake();
        $this->actingAsAdmin();
        $this->relay->shouldReceive('instancesChanged')->twice();
        $talkgroup = Talkgroup::factory()->create();
        $id = $talkgroup->instance_id;

        $component = Livewire::test(Instances::class)->call('sync', $id);
        Bus::assertDispatched(SyncDirectory::class);

        $component->call('setEnabled', $id, false);
        $this->assertFalse(Instance::sole()->enabled);

        $component->call('delete', $id);
        $this->assertSame(0, Instance::count());
        $this->assertModelMissing($talkgroup);
    }

    public function test_a_stopped_relay_is_pointed_out(): void
    {
        $this->actingAsAdmin();
        $this->relay->shouldReceive('isRunning')->andReturn(false);

        Livewire::test(Instances::class)->assertSee('The relay is not running');
    }

    private function actingAsAdmin(): void
    {
        $this->actingAs(User::factory()->admin()->create());
    }
}
