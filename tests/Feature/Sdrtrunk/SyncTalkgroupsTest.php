<?php

namespace Tests\Feature\Sdrtrunk;

use App\Actions\Instances\SyncTalkgroups;
use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Models\Talkgroup;
use App\Relay\RelayControl;
use App\Sdrtrunk\ApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncTalkgroupsTest extends TestCase
{
    use RefreshDatabase;

    private Instance $instance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(RelayControl::class)->shouldReceive('instancesChanged')->byDefault();
        $this->instance = Instance::factory()->create();
    }

    public function test_aliases_with_talkgroups_are_copied(): void
    {
        $this->sync([
            $this->alias(1, 'Fire', 101),
            ['ids' => [['type' => 'talkgroupRange', 'protocol' => 'APCO25', 'min' => 200, 'max' => 299], ['type' => 'priority', 'priority' => 5]]] + $this->alias(2, 'Works', 0),
            ['ids' => [['type' => 'radio', 'protocol' => 'APCO25', 'value' => 5]]] + $this->alias(3, 'Engine 1', 0),
        ]);

        $this->assertSame(['Fire' => '101', 'Works' => '200–299'], $this->talkgroups());
        $this->assertSame('nightly', $this->instance->refresh()->sdrtrunk_version);
        $this->assertNotNull($this->instance->directory_synced_at);
    }

    public function test_a_renamed_or_renumbered_alias_keeps_its_talkgroup(): void
    {
        $this->sync([$this->alias(1, 'Fire', 101), $this->alias(2, 'EMS', 102)]);
        [$fire, $ems] = [$this->idOf('Fire'), $this->idOf('EMS')];

        $this->sync([$this->alias(1, 'Fire Dispatch', 101), $this->alias(2, 'EMS', 202)]);

        $this->assertSame(['EMS' => '202', 'Fire Dispatch' => '101'], $this->talkgroups());
        $this->assertSame($fire, $this->idOf('Fire Dispatch'));
        $this->assertSame($ems, $this->idOf('EMS'));
    }

    public function test_another_playlist_does_not_take_over_talkgroups_with_the_same_alias_ids(): void
    {
        $this->sync([$this->alias(1, 'Fire', 101)]);
        $fire = $this->idOf('Fire');

        $this->sync([$this->alias(1, 'Airport', 900)]);

        $this->assertSame(['Airport' => '900'], $this->talkgroups());
        $this->assertNotSame($fire, $this->idOf('Airport'));
        $this->assertNotNull(Talkgroup::findOrFail($fire)->removed_at);
    }

    public function test_a_returning_alias_gets_its_talkgroup_back_under_a_new_id(): void
    {
        $this->sync([$this->alias(1, 'Fire', 101)]);
        $fire = $this->idOf('Fire');
        $this->sync([]);
        $this->assertSame([], $this->talkgroups());

        $this->sync([$this->alias(7, 'Fire', 101)]);

        $this->assertSame($fire, $this->idOf('Fire'));
        $this->assertSame(7, Talkgroup::findOrFail($fire)->alias_id);
    }

    public function test_swapped_alias_ids_do_not_swap_talkgroups(): void
    {
        $this->sync([$this->alias(1, 'Fire', 101), $this->alias(2, 'EMS', 102)]);
        [$fire, $ems] = [$this->idOf('Fire'), $this->idOf('EMS')];

        $this->sync([$this->alias(1, 'EMS', 102), $this->alias(2, 'Fire', 101)]);

        $this->assertSame([$fire, $ems], [$this->idOf('Fire'), $this->idOf('EMS')]);
    }

    public function test_instances_have_separate_talkgroups(): void
    {
        $other = Talkgroup::factory()->create(['alias_id' => 1, 'name' => 'Other']);

        $this->sync([$this->alias(1, 'Fire', 101)]);

        $this->assertNull($other->refresh()->removed_at);
        $this->assertSame('Other', $other->name);
    }

    public function test_nothing_changes_when_a_page_of_aliases_fails(): void
    {
        $this->sync([$this->alias(1, 'Fire', 101)]);

        Http::fake([
            '*/system' => Http::response(['version' => 'nightly']),
            '*/aliases*' => Http::sequence()->push(['items' => [$this->alias(2, 'EMS', 102)], 'nextCursor' => '2'])->pushStatus(500),
        ]);

        try {
            app(SyncTalkgroups::class)->sync($this->instance);
            $this->fail('Expected an exception');
        } catch (ApiException) {
            $this->assertSame(['Fire' => '101'], $this->talkgroups());
        }
    }

    public function test_the_job_gives_up_quietly_on_a_refused_token_and_skips_disabled_instances(): void
    {
        Http::fake(['*' => Http::response(['title' => 'Unauthorized'], 401)]);
        SyncDirectory::dispatchSync($this->instance->id);
        Http::assertSentCount(1);

        $this->instance->update(['enabled' => false]);
        SyncDirectory::dispatchSync($this->instance->id);
        Http::assertSentCount(1);
    }

    /**
     * @param  list<array<string, mixed>>  $aliases
     */
    private function sync(array $aliases): void
    {
        Http::swap(new Factory);
        Http::fake([
            '*/system' => Http::response(['version' => 'nightly']),
            '*/aliases*' => Http::response(['items' => $aliases, 'nextCursor' => null]),
        ]);

        app(SyncTalkgroups::class)->sync($this->instance);

        Http::swap(new Factory);
    }

    /**
     * @return array<string, mixed>
     */
    private function alias(int $id, string $name, int $talkgroup): array
    {
        return [
            'id' => $id, 'name' => $name, 'list' => 'Demo', 'group' => null, 'color' => '#cc2200', 'iconName' => null,
            'ids' => [['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => $talkgroup]], 'actions' => [],
        ];
    }

    /**
     * @return array<string, string> numbers by name
     */
    private function talkgroups(): array
    {
        return $this->instance->talkgroups()->current()->orderBy('name')->get()
            ->mapWithKeys(fn (Talkgroup $talkgroup): array => [$talkgroup->name => $talkgroup->numbers])->all();
    }

    private function idOf(string $name): string
    {
        return $this->instance->talkgroups()->current()->where('name', $name)->sole()->id;
    }
}
