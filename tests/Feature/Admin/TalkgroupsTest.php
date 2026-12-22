<?php

namespace Tests\Feature\Admin;

use App\Jobs\SyncDirectory;
use App\Livewire\Admin\Talkgroups;
use App\Models\Instance;
use App\Models\User;
use App\Sdrtrunk\AliasSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TalkgroupsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> aliases of the fake sdrtrunk, by id */
    private array $aliases = [];

    /** @var list<string> */
    private array $permissions = ['playlist.read', 'playlist.write'];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->aliases = [
            1 => $this->alias(1, 'Fire Dispatch', [['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => 101], ['type' => 'radio', 'protocol' => 'APCO25', 'value' => 5], ['type' => 'record']]),
            2 => $this->alias(2, 'Fireground', [['type' => 'talkgroupRange', 'protocol' => 'APCO25', 'min' => 200, 'max' => 299], ['type' => 'priority', 'priority' => -1], ['type' => 'broadcastChannel', 'channel' => 'Feed']]),
            3 => $this->alias(3, 'Statewide', [['type' => 'p25FullyQualifiedTalkgroup', 'protocol' => 'APCO25', 'wacn' => 1, 'system' => 2, 'value' => 3]]),
        ];

        Http::fake(fn (Request $request) => $this->sdrtrunk($request));
    }

    public function test_only_admins_can_view_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.talkgroups'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.talkgroups'))->assertOk();

        $this->actingAs(User::factory()->create());
        Livewire::test(Talkgroups::class)->assertForbidden();
    }

    public function test_the_aliases_are_read_from_sdrtrunk(): void
    {
        Instance::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $loaded = Livewire::test(Talkgroups::class)->call('load')->effects['returns'][0];

        $this->assertTrue($loaded['writable']);
        $this->assertSame(
            [
                ['Fire Dispatch', 'APCO-25', '101', 'Default', 'Yes', '', []],
                ['Fireground', 'APCO-25', '200-299', 'Do not monitor', 'No', 'Feed', []],
                ['Statewide', '', '3', 'Default', 'No', '', ['protocol', 'talkgroup']],
            ],
            array_map(fn (array $row): array => [$row['name'], $row['protocol'], $row['talkgroup'], $row['listen'], $row['record'], $row['stream'], $row['locked']], $loaded['rows']),
        );
    }

    public function test_without_permission_to_change_aliases_the_page_is_read_only(): void
    {
        $this->permissions = ['playlist.read'];
        Instance::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->assertFalse(Livewire::test(Talkgroups::class)->call('load')->effects['returns'][0]['writable']);
    }

    public function test_changes_go_to_sdrtrunk_and_keep_what_the_sheet_does_not_show(): void
    {
        Instance::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $results = Livewire::test(Talkgroups::class)->call('save', [
            ['key' => 'alias-1', 'id' => 1, 'values' => ['name' => 'Fire Main', 'talkgroup' => '101, 103-104', 'listen' => 'p2'], 'delete' => false],
            ['key' => 'alias-2', 'id' => 2, 'values' => [], 'delete' => true],
            ['key' => 'new-1', 'id' => null, 'values' => ['list' => 'Demo', 'name' => 'EMS', 'protocol' => 'p25', 'talkgroup' => '301', 'color' => 'FF8800', 'record' => 'yes'], 'delete' => false],
        ])->effects['returns'][0];

        $this->assertSame([null, null, null], array_column($results, 'error'));
        $this->assertSame(['Fire Main', null, 'EMS'], array_map(fn (array $result): ?string => $result['row']['name'] ?? null, $results));

        // Only what changed is sent, and the radio id stays
        $this->assertSame('Fire Main', $this->aliases[1]['name']);
        $this->assertSame([
            ['type' => 'radio', 'protocol' => 'APCO25', 'value' => 5],
            ['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => 101],
            ['type' => 'talkgroupRange', 'protocol' => 'APCO25', 'min' => 103, 'max' => 104],
            ['type' => 'priority', 'priority' => 2],
            ['type' => 'record'],
        ], $this->aliases[1]['ids']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && array_keys($request->data()) === ['name', 'ids'] && $request->hasHeader('If-Match', '"1"'));

        $this->assertArrayNotHasKey(2, $this->aliases);
        $this->assertSame(['#ff8800', [['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => 301], ['type' => 'record']]], [$this->aliases[4]['color'], $this->aliases[4]['ids']]);
        Bus::assertDispatched(SyncDirectory::class);
    }

    public function test_a_change_that_sdrtrunk_refuses_is_explained_and_the_others_are_made(): void
    {
        Instance::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $results = Livewire::test(Talkgroups::class)->call('save', [
            ['key' => 'alias-3', 'id' => 3, 'values' => ['talkgroup' => '5'], 'delete' => false],
            ['key' => 'alias-9', 'id' => 9, 'values' => ['name' => 'Gone'], 'delete' => false],
            ['key' => 'new-1', 'id' => null, 'values' => ['name' => 'No list'], 'delete' => false],
            ['key' => 'alias-1', 'id' => 1, 'values' => ['color' => ''], 'delete' => false],
        ])->effects['returns'][0];

        $this->assertStringContainsString('can’t be changed here', (string) $results[0]['error']);
        $this->assertStringContainsString('no longer has this alias', (string) $results[1]['error']);
        $this->assertSame('An alias list is required.', $results[2]['error']);
        $this->assertSame([null, '#000000'], [$results[3]['error'], $this->aliases[1]['color']]);
    }

    public function test_changes_are_checked(): void
    {
        Instance::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Talkgroups::class)
            ->call('save', [['key' => 'alias-1', 'id' => 1, 'values' => ['secret' => 'x'], 'delete' => false]])
            ->assertHasErrors('changes.0.values');
    }

    public function test_values_are_read_as_the_desktop_alias_sheet_reads_them(): void
    {
        $this->assertSame(['APCO25', 'NXDN', null], [AliasSheet::parseProtocol('P25 Phase 2'), AliasSheet::parseProtocol('nxdn'), AliasSheet::parseProtocol('FM')]);
        $this->assertSame([-1, 100, 7, null], [AliasSheet::parseListen('Muted'), AliasSheet::parseListen(''), AliasSheet::parseListen('Priority 7'), AliasSheet::parseListen('Priority 0')]);
        $this->assertSame([[101, 101], [200, 299]], AliasSheet::parseTalkgroups('101; 200–299'));
        $this->assertNull(AliasSheet::parseTalkgroups('abc'));
    }

    /**
     * @param  list<array<string, mixed>>  $ids
     * @return array<string, mixed>
     */
    private function alias(int $id, string $name, array $ids): array
    {
        return ['id' => $id, 'name' => $name, 'list' => 'Demo', 'group' => 'Fire', 'color' => '#000000', 'iconName' => null, 'streamTalkgroupAlias' => null, 'ids' => $ids, 'actions' => []];
    }

    /**
     * A fake sdrtrunk that keeps the aliases it is sent.
     */
    private function sdrtrunk(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $id = preg_match('#/aliases/(\d+)$#', $path, $match) === 1 ? (int) $match[1] : null;

        return match (true) {
            str_ends_with($path, '/auth/me') => Http::response(['permissions' => $this->permissions]),
            $id === null && $request->method() === 'GET' => Http::response(['items' => array_values($this->aliases), 'nextCursor' => null]),
            $id === null && $request->method() === 'POST' => Http::response($this->aliases[4] = ['id' => 4] + $request->data(), 201),
            ! isset($this->aliases[(int) $id]) => Http::response(['title' => 'Not found', 'status' => 404], 404),
            $request->method() === 'GET' => Http::response($this->aliases[(int) $id], 200, ['ETag' => '"1"']),
            $request->method() === 'DELETE' => (function () use ($id) {
                unset($this->aliases[(int) $id]);

                return Http::response(null, 204);
            })(),
            default => Http::response($this->aliases[(int) $id] = array_merge($this->aliases[(int) $id], $request->data())),
        };
    }
}
