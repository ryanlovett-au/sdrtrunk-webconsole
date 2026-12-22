<?php

namespace Tests\Feature;

use App\Models\ConsoleLayout;
use App\Models\Instance;
use App\Models\Talkgroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConsoleLayoutTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Talkgroup $fire;

    private Talkgroup $ems;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $instance = Instance::factory()->create();
        $this->fire = Talkgroup::factory()->for($instance)->create(['name' => 'Fire', 'alias_group' => 'Emergency']);
        $this->ems = Talkgroup::factory()->for($instance)->create(['name' => 'EMS', 'alias_group' => 'Emergency']);
        $this->actingAs($this->user);
    }

    public function test_guests_have_no_layouts(): void
    {
        auth()->logout();

        $this->getJson(route('console.talkgroups'))->assertUnauthorized();
        $this->postJson(route('console.layouts.store'))->assertUnauthorized();
        $this->patchJson(route('console.settings'))->assertUnauthorized();
    }

    public function test_a_saved_layout_is_used_from_then_on(): void
    {
        $this->getJson(route('console.layout'))->assertJsonPath('id', null)->assertJsonPath('columns', null)->assertJsonPath('groups.0.name', 'Emergency')->assertJsonPath('saved', []);

        $this->save([$this->group('a', [$this->ems]), $this->group('b', [$this->fire], ['column' => 5])])
            ->assertCreated()
            ->assertJsonPath('name', 'Mine')
            ->assertJsonPath('groups.0.cards.0.talkgroup.name', 'EMS')
            ->assertJsonPath('columns', [2, 1])
            ->assertJsonPath('groups.1.column', 1);

        $this->getJson(route('console.layout'))->assertJsonPath('name', 'Mine')->assertJsonPath('saved.0.name', 'Mine');
        $this->get(route('dashboard'))->assertOk()->assertSee('Mine');
    }

    public function test_a_layout_can_be_changed_and_deleted(): void
    {
        $id = $this->save([$this->group('a', [$this->fire])])->json('id');

        $this->putJson(route('console.layouts.update', $id), ['name' => 'Night', 'columns' => [], 'groups' => []])
            ->assertOk()->assertJsonPath('name', 'Night')->assertJsonPath('groups', []);

        $this->deleteJson(route('console.layouts.destroy', $id))->assertOk()->assertJsonPath('id', null)->assertJsonPath('groups.0.name', 'Emergency');
        $this->assertSame(0, ConsoleLayout::count());
    }

    public function test_the_layouts_of_somebody_else_are_out_of_reach(): void
    {
        $id = $this->save([$this->group('a', [$this->fire])])->json('id');
        $this->actingAs(User::factory()->create());

        $this->putJson(route('console.layouts.update', $id), ['name' => 'Taken', 'columns' => [], 'groups' => []])->assertNotFound();
        $this->deleteJson(route('console.layouts.destroy', $id))->assertNotFound();
        $this->saveSettings(['layout' => $id]);
        $this->getJson(route('console.layout'))->assertJsonPath('id', null)->assertJsonPath('saved', []);
    }

    public function test_a_talkgroup_has_one_card_and_has_to_exist(): void
    {
        $cards = [$this->fire->id, (string) Str::uuid(), $this->fire->id, 5];

        $this->postJson(route('console.layouts.store'), ['name' => 'Mine', 'columns' => [1], 'groups' => [
            ['id' => 'a', 'name' => 'A', 'column' => 0, 'cards' => $cards], ['id' => 'b', 'name' => 'B', 'column' => 0, 'cards' => $cards],
        ]])->assertCreated();

        $this->assertSame([[$this->fire->id], []], array_column(ConsoleLayout::sole()->groups, 'cards'));
    }

    public function test_a_talkgroup_that_sdrtrunk_lost_keeps_its_place(): void
    {
        $this->save([$this->group('a', [$this->fire, $this->ems])]);
        $this->fire->update(['removed_at' => now()]);

        $this->assertSame([false, true], array_column($this->getJson(route('console.layout'))->json('groups.0.cards.*.talkgroup'), 'available'));
        $this->assertSame(['EMS'], array_column($this->getJson(route('console.talkgroups'))->json(), 'name'));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('invalidLayouts')]
    public function test_invalid_layouts_are_refused(array $changes, string $field): void
    {
        $this->postJson(route('console.layouts.store'), $changes + ['name' => 'Mine', 'columns' => [1], 'groups' => []])->assertJsonValidationErrors($field);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidLayouts(): array
    {
        $group = ['id' => 'a', 'name' => 'A', 'column' => 0, 'cards' => []];

        return [
            'no name' => [['name' => ''], 'name'],
            'no groups' => [['groups' => null], 'groups'],
            'group without a name' => [['groups' => [['name' => ' '] + $group]], 'groups.0.name'],
            'group twice' => [['groups' => [$group, $group]], 'groups.0.id'],
            'too wide' => [['columns' => [7]], 'columns.0'],
            'no column' => [['groups' => [['column' => null] + $group]], 'groups.0.column'],
            'cards that are no list' => [['groups' => [['cards' => 'x'] + $group]], 'groups.0.cards'],
        ];
    }

    public function test_a_layout_with_a_huge_number_of_cards_is_refused(): void
    {
        $cards = array_fill(0, 4000, 'not-a-talkgroup');
        $group = fn (string $id): array => ['id' => $id, 'name' => 'Group', 'column' => 0, 'cards' => $cards];

        $this->save([$group('a'), $group('b'), $group('c')])->assertUnprocessable()->assertJsonValidationErrors('groups');

        // Only what can be a talkgroup is looked up, in parts
        $ids = array_map(fn (): string => (string) Str::uuid(), range(1, 2500));
        DB::enableQueryLog();
        $this->save([['cards' => [...array_slice($cards, 0, 2000), ...$ids, $this->fire->id]] + $group('a')])->assertCreated();
        $this->assertSame([1000, 1000, 501], array_values(array_map(fn (array $query): int => count($query['bindings']), array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from "talkgroups" where "talkgroups"."id" in') && count($query['bindings']) > 1))));
        $this->assertSame([$this->fire->id], ConsoleLayout::sole()->groups[0]['cards']);
    }

    public function test_settings_are_kept_in_the_account_and_cleaned_up(): void
    {
        $this->saveSettings([
            'cards' => ['one' => ['volume' => 0.5, 'pan' => 'left', 'muted' => true, 'extra' => 1], 'two' => ['volume' => 9, 'pan' => 'up', 'muted' => 'yes'], 'three' => 'x'],
            'mutedGroups' => ['a'],
        ]);

        $this->assertEquals([
            'cards' => ['one' => ['volume' => 0.5, 'pan' => 'left', 'muted' => true], 'two' => ['volume' => 1, 'pan' => 'both', 'muted' => false]],
            'mutedGroups' => ['a'],
        ], $this->getJson(route('console.layout'))->json('settings'));
    }

    public function test_group_volumes_are_kept_and_cleaned_up(): void
    {
        $this->saveSettings(['groupVolumes' => ['a' => 0.4, 'b' => 1, 'c' => -2, 'd' => 'loud']]);
        $this->assertEquals(['a' => 0.4, 'c' => 0.0], $this->user->refresh()->console_settings['groupVolumes']);

        $this->saveSettings(['mutedGroups' => ['a']]);
        $this->assertEquals(['a' => 0.4, 'c' => 0.0], $this->user->refresh()->console_settings['groupVolumes']);

        $this->saveSettings(['groupVolumes' => []]);
        $this->assertSame([], $this->user->refresh()->console_settings['groupVolumes']);
    }

    public function test_two_browsers_do_not_undo_each_others_settings(): void
    {
        $loud = ['volume' => 1, 'pan' => 'left', 'muted' => false];
        $this->saveSettings(['cards' => ['one' => $loud, 'two' => $loud], 'mutedGroups' => ['a']]);
        $this->saveSettings(['cards' => ['two' => null, 'three' => $loud], 'collapsed' => ['b']]);
        $this->save([$this->group('a', [$this->fire])]);

        $settings = $this->user->refresh()->console_settings;
        $this->assertEqualsCanonicalizing(['one', 'three'], array_keys($settings['cards']));
        $this->assertSame([['a'], ['b'], ConsoleLayout::sole()->id], [$settings['mutedGroups'], $settings['collapsed'], $settings['layout']]);

        $this->saveSettings(['layout' => null]);
        $this->assertNull($this->getJson(route('console.layout'))->json('id'));
    }

    public function test_phones_keep_settings_of_their_own_which_start_as_those_of_the_computers(): void
    {
        $phone = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'];
        $loud = ['volume' => 1, 'pan' => 'left', 'muted' => false];
        $this->save([$this->group('a', [$this->fire])]);
        $this->saveSettings(['cards' => ['one' => $loud], 'collapsed' => ['a']]);

        // Until a phone changes something, it has the settings of the computers
        $this->assertSame(['a'], $this->withHeaders($phone)->getJson(route('console.layout'))->json('settings.collapsed'));
        $this->assertSame(ConsoleLayout::sole()->id, $this->withHeaders($phone)->getJson(route('console.layout'))->json('id'));

        $this->withHeaders($phone)->patchJson(route('console.settings'), ['collapsed' => [], 'layout' => null])->assertNoContent();

        $this->assertSame([[], null, ['one']], [
            $this->withHeaders($phone)->getJson(route('console.layout'))->json('settings.collapsed'),
            $this->withHeaders($phone)->getJson(route('console.layout'))->json('id'),
            array_keys($this->withHeaders($phone)->getJson(route('console.layout'))->json('settings.cards')),
        ]);

        // The computers keep theirs, and every phone shares the phones' settings
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)']);
        $this->assertSame([['a'], ConsoleLayout::sole()->id], [
            $this->getJson(route('console.layout'))->json('settings.collapsed'),
            $this->getJson(route('console.layout'))->json('id'),
        ]);
        $android = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36'];
        $this->assertSame([], $this->withHeaders($android)->getJson(route('console.layout'))->json('settings.collapsed'));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function saveSettings(array $settings): void
    {
        $this->patchJson(route('console.settings'), $settings)->assertNoContent();
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     */
    private function save(array $groups): TestResponse
    {
        return $this->postJson(route('console.layouts.store'), ['name' => 'Mine', 'columns' => [2, 1], 'groups' => $groups]);
    }

    /**
     * @param  list<Talkgroup>  $cards
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function group(string $id, array $cards, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => 'Group '.$id, 'column' => 0, 'cards' => array_column($cards, 'id')];
    }
}
