<?php

namespace Tests\Feature;

use App\Models\Instance;
use App\Models\Talkgroup;
use App\Models\User;
use App\Relay\ConsoleTickets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->getJson(route('console.layout'))->assertUnauthorized();
        $this->postJson(route('console.ticket'))->assertUnauthorized();
    }

    public function test_operators_see_the_console_without_administration(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Activity log')
            ->assertDontSee(route('admin.instances'));
    }

    public function test_the_layout_groups_the_current_talkgroups(): void
    {
        $instance = Instance::factory()->create();
        Talkgroup::factory()->for($instance)->create(['name' => 'Fire Two', 'alias_group' => 'Fire']);
        Talkgroup::factory()->for($instance)->create(['name' => 'Fire One', 'alias_group' => 'Fire']);
        Talkgroup::factory()->for($instance)->create(['name' => 'Airport', 'alias_group' => null]);
        Talkgroup::factory()->for($instance)->removed()->create();
        Talkgroup::factory()->for(Instance::factory()->disabled())->create();

        $groups = $this->actingAs(User::factory()->create())->getJson(route('console.layout'))->assertOk()->json('groups');

        $this->assertSame(['Fire', 'Other'], array_column($groups, 'name'));
        $this->assertSame(['Fire One', 'Fire Two'], array_column(array_column($groups[0]['cards'], 'talkgroup'), 'name'));
    }

    public function test_groups_of_several_instances_are_kept_apart(): void
    {
        foreach (['North', 'South'] as $name) {
            Talkgroup::factory()->for(Instance::factory()->create(['name' => $name]))->create(['alias_group' => 'Fire']);
        }

        $this->actingAs(User::factory()->create())
            ->getJson(route('console.layout'))
            ->assertJsonPath('groups.0.name', 'Fire – North')
            ->assertJsonPath('groups.1.name', 'Fire – South');
    }

    public function test_the_sites_of_a_radio_system_share_their_talkgroups(): void
    {
        $identifiers = [['protocol' => 'APCO25', 'value' => 101]];
        $north = Talkgroup::factory()->for(Instance::factory()->create(['name' => 'North', 'radio_system' => 'GRN']))->create(['name' => 'Fire North', 'alias_group' => 'Fire', 'identifiers' => $identifiers]);
        $south = Talkgroup::factory()->for(Instance::factory()->create(['name' => 'South', 'radio_system' => 'grn']))->create(['name' => 'Fire South', 'alias_group' => 'Fire', 'identifiers' => $identifiers]);
        Talkgroup::factory()->for(Instance::factory()->create(['name' => 'City']))->create(['name' => 'City Fire', 'alias_group' => 'Fire', 'identifiers' => $identifiers]);
        $this->actingAs(User::factory()->create());

        $groups = $this->getJson(route('console.layout'))->json('groups');
        $this->assertSame(['Fire – City', 'Fire – GRN'], array_column($groups, 'name'));
        $this->assertSame([['City Fire'], ['Fire North']], array_map(fn (array $group): array => array_column(array_column($group['cards'], 'talkgroup'), 'name'), $groups));

        $talkgroups = $this->getJson(route('console.talkgroups'))->json();
        $this->assertSame(['City Fire', 'Fire North'], array_column($talkgroups, 'name'));
        $this->assertSame(['City', 'GRN'], array_column($talkgroups, 'system'));
        $this->assertSame($north->load('instance')->sharedKey(), $south->load('instance')->sharedKey());
    }

    public function test_a_signed_in_browser_gets_a_ticket(): void
    {
        $user = User::factory()->create();
        $this->mock(ConsoleTickets::class)->shouldReceive('issue')->once()->withArgs(fn (User $issuedTo): bool => $issuedTo->is($user))->andReturn('the-ticket');

        $this->actingAs($user)->postJson(route('console.ticket'))->assertOk()->assertExactJson(['ticket' => 'the-ticket']);
    }
}
