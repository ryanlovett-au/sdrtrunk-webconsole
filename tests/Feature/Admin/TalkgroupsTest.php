<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Talkgroups;
use App\Models\Talkgroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TalkgroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admins_can_view_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.talkgroups'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.talkgroups'))->assertOk();
    }

    public function test_talkgroups_can_be_searched_and_removed_ones_are_hidden(): void
    {
        $fire = Talkgroup::factory()->create(['name' => 'Fire Dispatch', 'numbers' => '101']);
        Talkgroup::factory()->create(['name' => 'EMS Dispatch', 'alias_group' => 'EMS', 'numbers' => '1201']);
        Talkgroup::factory()->removed()->create(['name' => 'Old Channel']);

        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Talkgroups::class)
            ->assertSee(['Fire Dispatch', 'EMS Dispatch'])
            ->assertDontSee('Old Channel')
            ->set('search', '1201')
            ->assertSee('EMS Dispatch')
            ->assertDontSee('Fire Dispatch')
            ->set('search', 'fire')
            ->assertSee('Fire Dispatch')
            ->set('search', '')
            ->set('instance', $fire->instance_id)
            ->assertSee('Fire Dispatch')
            ->assertDontSee('EMS Dispatch');
    }

    public function test_horizon_is_for_admins(): void
    {
        $this->assertTrue(User::factory()->admin()->create()->can('viewHorizon'));
        $this->assertFalse(User::factory()->create()->can('viewHorizon'));
    }
}
