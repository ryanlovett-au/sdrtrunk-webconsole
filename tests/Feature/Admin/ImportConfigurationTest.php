<?php

namespace Tests\Feature\Admin;

use App\Actions\Console\BuildDefaultLayout;
use App\Actions\Instances\SyncTalkgroups;
use App\Jobs\SyncDirectory;
use App\Livewire\Admin\ImportConfiguration;
use App\Models\Instance;
use App\Models\Talkgroup;
use App\Models\User;
use App\Relay\RelayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class ImportConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private const string API = 'http://sdrtrunk.test:8080/api/v1';

    private const array PERMISSIONS = ['playlist.read', 'playlist.write', 'playlist.activate', 'tuner.read', 'tuner.control'];

    private const string XML = '<playlist version="4"><alias name="Engine" list="Demo"><id type="talkgroup" protocol="APCO25" value="100"/></alias><alias name="Empty"/><channel name="Site 1" enabled="true"><alias_list_name>Demo</alias_list_name></channel></playlist>';

    private Instance $instance;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tmp-for-tests');
        Bus::fake();
        Http::preventStrayRequests();
        $this->travelTo('2026-12-22 10:00:00');
        $this->instance = Instance::factory()->create(['api_token' => 'listener']);
    }

    public function test_only_admins_can_import(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.instances.import', $this->instance))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.instances.import', $this->instance))->assertOk()->assertSee('Configuration file');
    }

    public function test_the_contents_of_the_file_are_shown_before_anything_is_sent(): void
    {
        $this->upload()
            ->assertHasNoErrors()
            ->assertSet('playlist', 'default')
            ->assertSet('name', 'default 2026-12-22')
            ->assertSee('1 channel and 2 aliases')
            ->assertSee('Airspy')
            ->assertSee('2 cards in 2 groups')
            ->assertSee('starts with http');

        Http::assertNothingSent();
    }

    public function test_a_configuration_is_imported_with_the_channels_started_last(): void
    {
        $this->fakeSdrtrunk();

        $this->upload()->set('token', 'admin-secret')->call('import')
            ->assertHasNoErrors()
            ->assertSet('importError', null)
            ->assertSet('token', '')
            ->assertSet('file', null)
            ->assertSee('Added the playlist default 2026-12-22.')
            ->assertSee('Applied the tuner settings to Airspy R2.')
            ->assertSee('Started Site 1.')
            ->assertSee('Imported the console layout: 2 cards.');

        $this->assertSame(['POST /playlists/import?name=default%202026-12-22', 'POST /playlists/default%202026-12-22/activate', 'PUT /tuners/usb-1/configuration', 'POST /playlists/default%202026-12-22/activate'], $this->changes());

        [$import, $stop, $tuner, $start] = Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->pluck(0)->all();
        $this->assertSame(self::XML, $import->body());
        $this->assertTrue($import->hasHeader('Authorization', 'Bearer admin-secret'));
        $this->assertSame(['startAutoStart' => false], $stop->data());
        $this->assertSame(['startAutoStart' => true], $start->data());
        $this->assertTrue($tuner->hasHeader('If-Match', '"v1"'));
        $this->assertEquals([
            'type' => 'airspyTunerConfiguration', 'uniqueID' => 'Airspy USB Bus:1 Port:2', 'frequency' => 450000000,
            'frequencyCorrection' => 1.5, 'biasT' => false, 'gain' => 'LINEARITY_14', 'sampleRate' => 10000000,
        ], json_decode($tuner->body(), true));

        Bus::assertDispatched(SyncDirectory::class, fn (SyncDirectory $job): bool => $job->instanceId === $this->instance->id);
        $this->assertSame('listener', $this->instance->refresh()->api_token);
        $this->assertStringNotContainsString('admin-secret', (string) json_encode(DB::table('instances')->get()));
        // Livewire keeps a note of the upload's name until its daily cleanup, but the contents are gone
        $this->assertSame([], preg_grep('/\.json$/', Storage::disk('tmp-for-tests')->allFiles(), PREG_GREP_INVERT));
    }

    public function test_the_tuners_and_layout_can_be_left_out(): void
    {
        $this->fakeSdrtrunk(permissions: ['playlist.read', 'playlist.write', 'playlist.activate']);

        $this->upload()->set('withTuners', false)->set('withLayout', false)->set('token', 'admin')->call('import')->assertSee('Started Site 1.');

        $this->assertCount(2, $this->changes());
        $this->assertNull($this->instance->refresh()->console_layout);
    }

    public function test_a_playlist_that_runs_programs_has_to_be_trusted(): void
    {
        $this->fakeSdrtrunk();
        $xml = '<playlist version="4"><alias name="A"><action type="scriptAction" script="/bin/x"/></alias><alias name="B"><action><type>scriptAction</type></action><action type="beepAction"/></alias><stream type="openMHz" name="x"/></playlist>';
        $component = $this->upload([
            'manifest.json' => json_encode(['format' => 'sdrtrunk-configuration', 'formatVersion' => 1, 'playlists' => [['name' => 'default.xml']]]),
            'playlists/default.xml' => $xml,
        ]);

        $component->assertSee('runs programs on the radio machine in 2 places')->assertSee('It sends calls to 1 streaming service')
            ->set('token', 'admin-secret')->call('import')->assertHasErrors('allowScripts');
        Http::assertNothingSent();

        $component->set('allowScripts', true)->set('token', 'admin-secret')->call('import')->assertHasNoErrors()->assertSee('Added the playlist');
        $this->upload()->assertDontSee('I trust these programs');
    }

    public function test_power_on_the_antenna_connector_is_never_changed(): void
    {
        $tuner = ['type' => 'networkTunerConfiguration', 'biasTEnabled' => false, 'bias_t_enabled' => false, 'gain' => 1];
        $this->fakeSdrtrunk();
        Http::swap(new Factory);
        Http::fake([
            self::API.'/auth/me' => Http::response(['permissions' => self::PERMISSIONS]),
            self::API.'/playlists' => Http::response(['items' => []]),
            self::API.'/playlists/*' => Http::response(['active' => 'x', 'started' => [], 'failed' => []], 201),
            self::API.'/tuners' => Http::response(['items' => [['key' => 'net', 'name' => 'Network']]]),
            self::API.'/tuners/net/configuration' => Http::response($tuner, 200, ['ETag' => '"v1"']),
        ]);

        $this->upload([
            'manifest.json' => json_encode(['format' => 'sdrtrunk-configuration', 'formatVersion' => 1, 'playlists' => [['name' => 'default.xml']], 'tuners' => true]),
            'playlists/default.xml' => self::XML,
            'tuners/tuner_configuration.json' => json_encode(['tunerConfigurations' => [['biasTEnabled' => true, 'bias_t_enabled' => true, 'gain' => 9] + $tuner]]),
        ])->set('token', 'admin-secret')->call('import')->assertHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->data() == ['gain' => 9] + $tuner);
    }

    public function test_a_small_file_with_huge_playlists_is_refused(): void
    {
        $names = ['a.xml', 'b.xml', 'c.xml'];
        $xml = '<playlist>'.str_repeat(' ', 8_000_000).'</playlist>';

        $this->upload([
            'manifest.json' => json_encode(['format' => 'sdrtrunk-configuration', 'formatVersion' => 1, 'playlists' => array_map(fn (string $name): array => ['name' => $name], $names)]),
            ...array_combine(array_map(fn (string $name): string => 'playlists/'.$name, $names), array_fill(0, 3, $xml)),
        ])->assertHasErrors('file')->assertSee('too large together');
    }

    public function test_a_file_that_was_not_imported_is_deleted_after_an_hour(): void
    {
        $this->travelBack();
        $this->upload();
        $files = fn (): array => FileUploadConfiguration::storage()->files(FileUploadConfiguration::path());
        $this->artisan('uploads:clean')->assertSuccessful();
        $this->assertNotEmpty($files());

        $this->travel(61)->minutes();
        $this->artisan('uploads:clean')->assertSuccessful();
        $this->assertSame([], $files());
    }

    public function test_a_token_without_permission_changes_nothing(): void
    {
        $this->fakeSdrtrunk(permissions: ['playlist.read', 'playlist.write', 'tuner.read', 'tuner.control']);

        $this->upload()->set('token', 'operator')->call('import')
            ->assertSee('missing a permission: playlist.activate')
            ->assertSet('steps', null)
            ->assertSet('token', '');

        $this->assertSame([], $this->changes());
    }

    public function test_a_name_that_is_taken_changes_nothing(): void
    {
        $this->fakeSdrtrunk();

        $this->upload()->set('name', 'default')->set('token', 'admin')->call('import')->assertSee('already has a playlist named default');

        $this->assertSame([], $this->changes());
    }

    public function test_a_name_that_the_api_refuses_is_not_sent(): void
    {
        $this->upload()->set('name', 'a/b')->set('token', 'admin')->call('import')->assertHasErrors('name');

        Http::assertNothingSent();
    }

    public function test_a_tuner_that_is_missing_or_refuses_does_not_stop_the_import(): void
    {
        $this->fakeSdrtrunk(tuners: []);
        $this->upload()->set('token', 'admin')->call('import')->assertSee('sdrtrunk has no such tuner')->assertSee('Started Site 1.');

        $this->fakeSdrtrunk(tunerUpdate: Http::response(['title' => 'Conflict', 'detail' => 'its sample rate is locked'], 409));
        $this->upload()->set('token', 'admin')->call('import')->assertSee('its sample rate is locked')->assertSee('Started Site 1.');
    }

    public function test_a_playlist_that_could_not_be_made_active_is_reported(): void
    {
        $this->fakeSdrtrunk(activate: Http::response(['title' => 'Unavailable', 'detail' => 'no database'], 503));

        $this->upload()->set('token', 'admin')->call('import')
            ->assertSee('The playlist was added, but could not be made active')
            ->assertSee('no database');

        $this->assertNull($this->instance->refresh()->console_layout);
        Bus::assertNotDispatched(SyncDirectory::class);
    }

    /**
     * @param  array<string, string>  $entries
     */
    #[DataProvider('unusableFiles')]
    public function test_other_files_are_refused(array $entries, string $expected): void
    {
        $this->upload($entries)->assertHasErrors('file')->assertSee($expected)->assertSet('file', null);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function unusableFiles(): array
    {
        $manifest = fn (array $changes): string => (string) json_encode([...['format' => 'sdrtrunk-configuration', 'formatVersion' => 1, 'playlists' => [['name' => 'default.xml']]], ...$changes]);

        return [
            'not a zip' => [[], 'not a zip file'],
            'another zip' => [['readme.txt' => 'hello'], 'not a configuration that sdrtrunk exported'],
            'newer format' => [['manifest.json' => $manifest(['formatVersion' => 2])], 'newer sdrtrunk'],
            'no playlists' => [['manifest.json' => $manifest(['playlists' => []])], 'no playlists'],
            'missing playlist' => [['manifest.json' => $manifest([])], 'default.xml is missing'],
            'broken playlist' => [['manifest.json' => $manifest([]), 'playlists/default.xml' => '<playlist><alias>'], 'can’t be read'],
            'other xml' => [['manifest.json' => $manifest([]), 'playlists/default.xml' => '<html/>'], 'can’t be read'],
        ];
    }

    public function test_the_imported_layout_is_linked_to_talkgroups_and_used(): void
    {
        $this->mock(RelayControl::class)->shouldReceive('instancesChanged');
        $this->instance->forceFill(['console_layout' => [
            ['name' => 'My favourites', 'cards' => [$this->card('Zebra', 2), $this->card('Engine', 1), $this->card('Gone', 9)]],
            ['name' => 'Nothing left', 'cards' => [$this->card('Engine', 99)]],
        ]])->save();
        $aliases = fn (string $engine): array => [$this->alias(1, $engine, 1), $this->alias(2, 'Zebra', 2), $this->alias(3, 'Other', 3)];

        $this->sync($aliases('Engine'));
        $this->assertSame(['My favourites' => ['Zebra', 'Engine'], 'Fire' => ['Other']], $this->layout());

        // A card stays with its talkgroup when that is renamed
        $this->sync($aliases('Engine One'));
        $this->assertSame(['My favourites' => ['Zebra', 'Engine One'], 'Fire' => ['Other']], $this->layout());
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
    }

    /**
     * @return array<string, list<string>> talkgroup names by group
     */
    private function layout(): array
    {
        return collect(app(BuildDefaultLayout::class)->build()['groups'])
            ->mapWithKeys(fn (array $group): array => [$group['name'] => array_map(fn (array $card): string => $card['talkgroup']['name'], $group['cards'])])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function alias(int $id, string $name, int $number): array
    {
        return ['id' => $id, 'list' => 'Demo', 'name' => $name, 'group' => 'Fire', 'ids' => [['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => $number]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function card(string $name, int $number): array
    {
        return ['list' => 'Demo', 'name' => $name, 'protocol' => 'APCO25', 'number' => $number];
    }

    /**
     * @return list<string> the requests that change sdrtrunk, in order
     */
    private function changes(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
            ->map(fn (array $pair): string => $pair[0]->method().' '.substr($pair[0]->url(), strlen(self::API)))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<array<string, mixed>>|null  $tuners
     */
    private function fakeSdrtrunk(array $permissions = self::PERMISSIONS, ?array $tuners = null, mixed $activate = null, mixed $tunerUpdate = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::API.'/auth/me' => Http::response(['permissions' => $permissions]),
            self::API.'/playlists' => Http::response(['items' => [['name' => 'default']]]),
            self::API.'/playlists/import*' => Http::response([], 201),
            self::API.'/playlists/*/activate' => $activate ?? fn (Request $request) => Http::response(['active' => 'x', 'started' => $request['startAutoStart'] ? ['Site 1'] : [], 'failed' => []]),
            self::API.'/tuners' => Http::response(['items' => $tuners ?? [['key' => 'usb-1', 'name' => 'Airspy R2'], ['key' => 'file', 'name' => 'Recording']]]),
            self::API.'/tuners/usb-1/configuration' => fn (Request $request) => $request->method() === 'PUT' ? ($tunerUpdate ?? Http::response([])) : Http::response([
                'type' => 'airspyTunerConfiguration', 'uniqueID' => 'Airspy USB Bus:1 Port:2', 'frequency' => 450000000,
                'frequencyCorrection' => 1.5, 'biasT' => false, 'gain' => 'LINEARITY_1', 'sampleRate' => 2500000,
            ], 200, ['ETag' => '"v1"']),
            self::API.'/tuners/file/configuration' => Http::response(['title' => 'Not found'], 404),
        ]);
    }

    /**
     * @param  array<string, string>|null  $entries  files in the zip, or empty for a file that is not a zip
     */
    private function upload(?array $entries = null): Testable
    {
        $layout = fn (string $name, int $order, array $signature): array => ['name' => $name, 'displayOrder' => $order, 'cards' => [['signature' => $signature]]];

        $entries ??= [
            'manifest.json' => json_encode(['format' => 'sdrtrunk-configuration', 'formatVersion' => 1, 'currentPlaylist' => 'default.xml', 'playlists' => [['name' => 'default.xml', 'consoleLayout' => true]], 'tuners' => true]),
            'playlists/default.xml' => self::XML,
            'playlists/default.console.json' => json_encode(['groups' => [
                $layout('Second', 1, ['aliasListName' => 'Demo', 'aliasName' => 'Other', 'protocol' => 'APCO25', 'talkgroup' => 101]),
                $layout('First', 0, ['aliasListName' => 'Demo', 'aliasName' => 'Engine', 'protocol' => 'APCO25', 'talkgroup' => 100]),
            ]]),
            'tuners/tuner_configuration.json' => json_encode(['tunerConfigurations' => [[
                'type' => 'airspyTunerConfiguration', 'uniqueID' => 'Airspy USB Bus:33 Port:1', 'frequency' => 101100000,
                'frequencyCorrection' => -0.3, 'biasT' => true, 'gain' => 'LINEARITY_14', 'sampleRate' => 10000000, 'newSetting' => 1,
            ]]]),
        ];

        $path = (string) tempnam(sys_get_temp_dir(), 'export');

        if ($entries === []) {
            file_put_contents($path, 'hello');
        } else {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            array_walk($entries, fn (string $content, string $name) => $zip->addFromString($name, $content));
            $zip->close();
        }

        $file = UploadedFile::fake()->createWithContent('export.zip', (string) file_get_contents($path));
        unlink($path);

        return Livewire::actingAs(User::factory()->admin()->create())
            ->test(ImportConfiguration::class, ['instance' => $this->instance])
            ->set('file', $file);
    }
}
