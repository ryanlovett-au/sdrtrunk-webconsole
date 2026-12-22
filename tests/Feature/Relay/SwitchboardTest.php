<?php

namespace Tests\Feature\Relay;

use App\Models\Talkgroup;
use App\Relay\ConsoleClient;
use App\Relay\EncryptionHistory;
use App\Relay\Switchboard;
use App\Relay\TalkgroupIndex;
use App\Sdrtrunk\AudioPacket;
use Tests\Fixtures\FakeConnection;
use Tests\TestCase;

class SwitchboardTest extends TestCase
{
    private Switchboard $switchboard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->switchboard = new Switchboard;
        $this->connectHome();
    }

    /**
     * Connects the sdrtrunk the tests use, with two talkgroups.
     */
    private function connectHome(): void
    {
        $this->switchboard->setInstance('home', 'Home');
        $this->switchboard->setOnline('home', true);
        $this->switchboard->setIndex('home', new TalkgroupIndex([
            (new Talkgroup)->forceFill(['id' => 'fire', 'alias_list' => 'Demo', 'identifiers' => [['protocol' => 'APCO25', 'value' => 101]]]),
            (new Talkgroup)->forceFill(['id' => 'ems', 'alias_list' => 'Demo', 'identifiers' => [['protocol' => 'APCO25', 'value' => 102]]]),
        ]));
    }

    public function test_a_browser_gets_the_calls_of_its_cards(): void
    {
        [$client, $connection] = $this->client(['fire']);

        $this->reportCall(1, 101, 'call.started');
        $this->reportCall(2, 102, 'call.started');
        $this->reportCall(3, 999, 'call.started');
        $this->reportCall(1, 101, 'call.updated', ['from' => ['value' => 5, 'formatted' => '5', 'alias' => 'Engine 1']]);
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE']);

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertSame([[true, null], [true, 'Engine 1'], [false, null]], array_map(fn (array $call): array => [$call['active'], $call['from']['alias']], $calls));
        $this->assertCount(1, array_unique(array_column($calls, 'id')));
        $this->assertSame(['fire'], $calls[0]['talkgroup_ids']);
        $this->assertSame([], $client->knownCalls);
    }

    public function test_a_browser_can_ask_for_every_call(): void
    {
        [, $connection] = $this->client([], allCalls: true);

        $this->reportCall(1, 101, 'call.started');
        $this->reportCall(2, 999, 'call.started');

        $this->assertCount(2, $connection->messages('call'));
    }

    public function test_nothing_is_sent_before_the_browser_subscribes(): void
    {
        $connection = new FakeConnection;
        $this->switchboard->addClient(new ConsoleClient(1, $connection));
        $this->reportCall(1, 101, 'call.started');

        $this->assertSame(['ready'], $connection->types());
        $this->assertTrue($connection->messages('ready')[0]['instances'][0]['online']);
    }

    public function test_calls_in_progress_and_recent_calls_arrive_on_subscribing(): void
    {
        $this->reportCall(1, 101, 'call.started');
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE']);
        $this->reportCall(2, 101, 'call.started');
        $this->reportCall(3, 102, 'call.started');

        [$client, $connection] = $this->client(['fire']);

        $this->assertSame([false, true], array_column($connection->messages('calls')[0]['calls'], 'active'));
        $this->assertCount(1, $client->knownCalls);
    }

    public function test_a_call_that_turns_out_to_be_for_another_talkgroup_is_taken_back(): void
    {
        [, $fire] = $this->client(['fire']);
        [, $ems] = $this->client(['ems']);

        $this->reportCall(1, 101, 'call.started');
        $this->reportCall(1, 102, 'call.updated');

        $this->assertSame(['ready', 'calls', 'call', 'call_removed'], $fire->types());
        $this->assertSame(['ready', 'calls', 'call'], $ems->types());
    }

    public function test_a_removed_call_disappears(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->reportCall(1, 101, 'call.started');
        $this->switchboard->callData('home', ['type' => 'call.removed', 'callKey' => 1]);

        $this->assertSame($connection->messages('call')[0]['call']['id'], $connection->messages('call_removed')[0]['id']);
    }

    public function test_an_encrypted_event_shows_as_a_call_until_it_goes_quiet(): void
    {
        [, $connection] = $this->client(['fire']);

        $this->reportEvent(now: 1000);
        $this->reportEvent(['durationMs' => 2000], now: 3000);
        $this->switchboard->endQuietEncryptedCalls(5999);
        $this->assertTrue($this->switchboard->hasEncryptedCalls());
        $this->switchboard->endQuietEncryptedCalls(6000);
        $this->assertFalse($this->switchboard->hasEncryptedCalls());

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertSame([[true, 0], [true, 2000], [false, 2000]], array_map(fn (array $call): array => [$call['active'], $call['duration_ms']], $calls));
        $this->assertCount(1, array_unique(array_column($calls, 'id')));
        $this->assertSame([true, ['fire']], [$calls[0]['encrypted'], $calls[0]['talkgroup_ids']]);

        // An event can change after the call. That only matters when the call went on.
        $this->reportEvent(['durationMs' => 2000, 'talkerAlias' => 'Late'], now: 6500);
        $this->assertCount(3, $connection->messages('call'));
        $this->reportEvent(['durationMs' => 5000], now: 7000);
        $this->assertSame([true, $calls[0]['id']], [$connection->messages('call')[3]['call']['active'], $connection->messages('call')[3]['call']['id']]);

        // It is still one call for learning whether the talkgroup is normally encrypted
        $this->switchboard->endQuietEncryptedCalls(10000);
        $this->completeCall(2, 101, encrypted: true);
        $this->assertFalse($this->switchboard->encryption()->isNormallyEncrypted('fire'));
    }

    public function test_a_call_in_the_clear_on_a_normally_encrypted_talkgroup_raises_an_alert(): void
    {
        $learned = [];
        $this->switchboard = new Switchboard(encryption: new EncryptionHistory(function (string $id, array $history) use (&$learned): void {
            $learned[] = [$id, $history['normally_encrypted'], $history['encrypted_streak'], $history['clear_streak']];
        }));
        $this->connectHome();
        [, $connection] = $this->client(['fire', 'ems']);

        $this->completeCall(1, 101, encrypted: true);
        $this->completeCall(2, 101, encrypted: true);
        $this->completeCall(3, 102);
        $this->assertSame([], array_filter(array_column(array_column($connection->messages('call'), 'call'), 'clear_alert')));

        $this->completeCall(4, 101, encrypted: true);
        $this->completeCall(5, 101);
        $this->completeCall(6, 102);

        $alerts = array_map(fn (array $message): array => [$message['call']['to']['value'], $message['call']['active'], $message['call']['clear_alert']], array_slice($connection->messages('call'), -4));
        $this->assertSame([[101, true, true], [101, false, true], [102, true, false], [102, false, false]], $alerts);
        $this->assertSame([['fire', false, 1, 0], ['fire', false, 2, 0], ['ems', false, 0, 1], ['fire', true, 3, 0], ['fire', true, 0, 1], ['ems', false, 0, 2]], $learned);
    }

    public function test_a_talkgroup_is_only_forgotten_after_five_calls_in_the_clear(): void
    {
        $this->switchboard->encryption()->remember('fire', ['normally_encrypted' => true, 'encrypted_streak' => 3, 'clear_streak' => 0]);
        [, $connection] = $this->client(['fire']);

        foreach (range(1, 6) as $key) {
            $this->completeCall($key, 101);
        }

        $starts = array_filter(array_column($connection->messages('call'), 'call'), fn (array $call): bool => $call['active']);
        $this->assertSame([true, true, true, true, true, false], array_column($starts, 'clear_alert'));
    }

    public function test_what_was_learned_since_wins_over_what_was_kept(): void
    {
        $history = $this->switchboard->encryption();

        foreach (range(1, 3) as $key) {
            $this->completeCall($key, 101, encrypted: true);
        }

        $history->remember('fire', ['normally_encrypted' => false, 'encrypted_streak' => 0, 'clear_streak' => 5]);
        $history->remember('ems', ['normally_encrypted' => true, 'encrypted_streak' => 9, 'clear_streak' => 0]);
        $this->assertSame([true, true], [$history->isNormallyEncrypted('fire'), $history->isNormallyEncrypted('ems')]);
    }

    public function test_events_that_are_not_encrypted_calls_are_ignored(): void
    {
        [, $connection] = $this->client([], allCalls: true);

        $this->reportEvent(['type' => 'CALL_GROUP', 'details' => 'PHASE 1 CHANNEL GRANT PRI4 CIRCUIT']);
        $this->reportEvent(['type' => 'CALL_GROUP', 'details' => 'NO ENCRYPTION UNENCRYPTED']);
        $this->reportEvent(['type' => 'CALL_GROUP', 'details' => null]);
        $this->reportEvent(['type' => 'DATA_CALL_ENCRYPTED']);
        $this->switchboard->eventData('home', ['type' => 'event.stored', 'eventKey' => 1, 'id' => 5], 0);
        $this->assertSame([], $connection->messages('call'));

        // Encryption that was only noticed during the call
        $this->reportEvent(['type' => 'CALL_GROUP', 'details' => 'PHASE 1 CALL ENCRYPTION:AES-256 KEY:1']);
        $this->assertCount(1, $connection->messages('call'));
    }

    public function test_an_encrypted_call_that_is_reported_both_ways_shows_once(): void
    {
        [, $connection] = $this->client(['fire']);
        $encrypted = ['encrypted' => true, 'frequency' => 413150000, 'startMs' => 1000, 'durationMs' => 3000];

        $this->reportEvent();
        $this->reportCall(1, 101, 'call.started', $encrypted);
        $this->assertCount(1, $connection->messages('call_removed'));
        $this->assertFalse($this->switchboard->hasEncryptedCalls());

        $this->reportEvent(['durationMs' => 500]);
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE'] + $encrypted);
        $this->reportEvent(['durationMs' => 3000]);
        $this->assertSame([true, true, false], array_column(array_column($connection->messages('call'), 'call'), 'active'));

        // The next one is a call of its own
        $this->reportEvent(['eventKey' => 2, 'startMs' => 9000]);
        $this->assertCount(4, $connection->messages('call'));
    }

    public function test_losing_sdrtrunk_ends_encrypted_calls_too(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->reportEvent();

        $this->switchboard->setOnline('home', false);

        $this->assertFalse($connection->messages('call')[1]['call']['active']);
        $this->assertFalse($this->switchboard->hasEncryptedCalls());
    }

    public function test_losing_sdrtrunk_ends_its_calls_and_clears_its_channels(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->switchboard->channelData('home', ['type' => 'snapshot', 'statuses' => [$this->channel('1', 'CONTROL')]]);
        $this->reportCall(1, 101, 'call.started');

        $this->switchboard->setOnline('home', false);

        $this->assertFalse($connection->messages('call')[1]['call']['active']);
        $instance = last($connection->messages('instance'))['instance'];
        $this->assertFalse($instance['online']);
        $this->assertSame([], $instance['channels']);
    }

    public function test_a_restarted_sdrtrunk_reuses_call_keys_for_new_calls(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->reportCall(1, 101, 'call.started');
        $this->switchboard->callData('home', ['type' => 'call.snapshot', 'calls' => []]);
        $this->reportCall(1, 101, 'call.started');

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertSame([true, false, true], array_column($calls, 'active'));
        $this->assertNotSame($calls[0]['id'], $calls[2]['id']);
    }

    public function test_channels_are_sent_when_they_change_but_traffic_channels_are_not(): void
    {
        [, $connection] = $this->client([]);

        foreach ([$this->channel('1', 'IDLE'), $this->channel('1', 'IDLE'), $this->channel('1', 'CONTROL'), $this->channel('1/T5', 'CALL', 'TRAFFIC')] as $status) {
            $this->switchboard->channelData('home', ['type' => 'channel.status', 'status' => $status]);
        }

        $states = array_map(fn (array $message): string => $message['instance']['channels'][0]['state'], $connection->messages('instance'));
        $this->assertSame(['IDLE', 'CONTROL'], $states);
    }

    public function test_audio_follows_the_talkgroups_that_are_listened_to(): void
    {
        [, $fire] = $this->client(['fire']);
        [$both] = $this->client([]);
        $this->switchboard->subscribe($both, ['fire' => false, 'ems' => true], true);

        $this->reportCall(1, 101, 'call.started');
        $this->sendAudio(1, 0);
        $this->assertCount(1, $fire->binary);

        // The call was for another talkgroup after all
        $this->reportCall(1, 102, 'call.updated');
        $this->sendAudio(1, 1);
        $this->assertCount(1, $fire->binary);
    }

    public function test_calls_are_not_sent_again_when_only_the_audio_changes(): void
    {
        [$client, $connection] = $this->client(['fire']);

        $this->switchboard->subscribe($client, ['fire' => false], false);
        $this->assertCount(1, $connection->messages('calls'));

        $this->switchboard->subscribe($client, ['fire' => false], true);
        $this->switchboard->subscribe($client, ['ems' => false], true);
        $this->assertCount(3, $connection->messages('calls'));
    }

    public function test_the_last_audio_of_a_call_arrives_after_its_end(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->reportCall(1, 101, 'call.started');
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE']);
        $this->sendAudio(1, 0);
        $this->sendAudio(99, 0);

        $this->assertCount(1, $connection->binary);
    }

    public function test_lost_packets_start_a_new_message_with_their_own_number(): void
    {
        [, $connection] = $this->client(['fire']);
        $this->reportCall(1, 101, 'call.started');
        $this->sendAudio(1, 0, 1, 2, 7, 8);

        $this->assertSame([[0, 3], [7, 2]], array_map(fn (string $message): array => array_values(unpack('x5/nsequence/Ccount', $message)), $connection->binary));
    }

    public function test_a_browser_that_falls_behind_gets_calls_but_no_audio_until_it_catches_up(): void
    {
        [, $connection] = $this->client(['fire']);
        $connection->keepsUp = false;
        $this->reportCall(1, 101, 'call.started');
        $this->sendAudio(1, 0);
        $this->reportCall(1, 101, 'call.updated', ['durationMs' => 500]);

        $this->assertSame([], $connection->binary);
        $this->assertCount(2, $connection->messages('call'));

        $connection->keepsUp = true;
        $connection->emit('drain');
        $this->sendAudio(1, 1);
        $this->assertCount(1, $connection->binary);
    }

    public function test_old_calls_are_forgotten(): void
    {
        $this->reportCall(1, 101, 'call.started');

        for ($key = 2; $key < Switchboard::RECENT_CALLS + 50; $key++) {
            $this->reportCall($key, 101, 'call.ended', ['state' => 'COMPLETE']);
        }

        [, $connection] = $this->client(['fire']);
        $calls = $connection->messages('calls')[0]['calls'];

        $this->assertCount(Switchboard::RECENT_CALLS, $calls);
        $this->assertTrue($calls[0]['active'], 'A long call is kept until it ends');
    }

    public function test_the_sites_of_a_radio_system_share_talkgroups(): void
    {
        $this->connectNorth('system:grn');
        [, $connection] = $this->client(['north-fire']);

        // Heard only at home, it is still a call for the talkgroup of the other site
        $this->reportCall(1, 101, 'call.started');
        $this->report('north', 1, 102, 'call.started');

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertCount(1, $calls);
        $this->assertSame(['fire', 'north-fire'], $calls[0]['talkgroup_ids']);
    }

    public function test_other_radio_systems_keep_their_own_talkgroups_and_calls(): void
    {
        $this->connectNorth('instance:north');
        [, $connection] = $this->client(['fire', 'north-fire']);

        $this->reportCall(1, 101, 'call.started');
        $this->report('north', 1, 101, 'call.started');

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertSame([['fire'], ['north-fire']], array_column($calls, 'talkgroup_ids'));
        $this->assertNotSame($calls[0]['id'], $calls[1]['id']);
    }

    public function test_a_call_that_several_sites_hear_is_one_call(): void
    {
        $this->connectNorth('system:grn');
        [, $connection] = $this->client(['fire']);

        $this->reportCall(1, 101, 'call.started', ['startMs' => 10_000]);
        $this->report('north', 7, 101, 'call.started', ['startMs' => 10_300, 'from' => ['value' => 5, 'formatted' => '5', 'alias' => 'Engine 1']]);
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE', 'startMs' => 10_000, 'durationMs' => 4000]);
        $this->report('north', 7, 101, 'call.ended', ['state' => 'COMPLETE', 'startMs' => 10_300, 'durationMs' => 4500, 'from' => ['value' => 5, 'formatted' => '5', 'alias' => 'Engine 1']]);

        $calls = array_column($connection->messages('call'), 'call');
        $this->assertCount(1, array_unique(array_column($calls, 'id')));
        $this->assertSame(['home', 'north'], end($calls)['instance_ids']);
        $this->assertSame([true, true, true, false], array_column($calls, 'active'), 'It goes on while a site still hears it');
        $this->assertSame([10_000, 4800, 'Engine 1'], [end($calls)['started_at'], end($calls)['duration_ms'], end($calls)['from']['alias']]);
        $this->assertSame(['fire', 'north-fire'], end($calls)['talkgroup_ids']);
    }

    public function test_a_late_report_joins_the_call_it_belongs_to(): void
    {
        $this->connectNorth('system:grn');
        [, $connection] = $this->client(['fire', 'ems']);

        $this->reportCall(1, 101, 'call.started', ['startMs' => 10_000]);
        $this->reportCall(1, 101, 'call.ended', ['state' => 'COMPLETE', 'startMs' => 10_000, 'durationMs' => 2000]);
        $this->reportCall(2, 101, 'call.started', ['startMs' => 13_000]);
        // North is slow to report the first call, and then reports the reply
        $this->report('north', 1, 101, 'call.started', ['startMs' => 10_100]);
        $this->report('north', 2, 101, 'call.started', ['startMs' => 13_050]);
        // Another talkgroup is another call
        $this->report('north', 3, 102, 'call.started', ['startMs' => 13_050]);

        $this->assertSame([
            ['home', 'north'],
            ['home', 'north'],
            ['north'],
        ], array_values(array_map(fn (array $call): array => $call['instance_ids'], $this->latestCalls($connection))));
    }

    public function test_the_audio_of_a_shared_call_comes_from_one_site_and_carries_on_from_another(): void
    {
        $this->connectNorth('system:grn');
        [, $connection] = $this->client(['fire']);

        $this->reportCall(1, 101, 'call.started', ['startMs' => 10_000]);
        $this->report('north', 7, 101, 'call.started', ['startMs' => 10_000]);

        $this->sendAudioFrom('home', 1, now: 0, sequences: [0, 1, 2]);
        $this->sendAudioFrom('north', 7, now: 100, sequences: [0, 1, 2]);
        $this->assertSame([[0, 3]], $this->batches($connection));

        // Home stops hearing it. North takes over from where the audio got to.
        $this->sendAudioFrom('north', 7, now: 700, sequences: [2, 3, 4]);
        $this->sendAudioFrom('home', 1, now: 750, sequences: [3]);
        $this->assertSame([[0, 3], [3, 2]], $this->batches($connection));
    }

    public function test_a_site_that_stops_reporting_a_shared_call_leaves_it_to_the_others(): void
    {
        $this->connectNorth('system:grn');
        [, $connection] = $this->client(['fire']);

        $this->reportCall(1, 101, 'call.started');
        $this->report('north', 7, 101, 'call.started');
        $this->switchboard->callData('home', ['type' => 'call.removed', 'callKey' => 1]);

        $this->assertSame([], $connection->messages('call_removed'));
        $this->assertSame(['north'], array_values($this->latestCalls($connection))[0]['instance_ids']);

        $this->switchboard->setOnline('north', false);
        $this->assertFalse(array_values($this->latestCalls($connection))[0]['active']);
    }

    public function test_nonsense_from_sdrtrunk_does_not_get_in_the_way(): void
    {
        [, $connection] = $this->client([], allCalls: true);
        $deep = json_decode(str_repeat('[', 500).str_repeat(']', 500), true);

        $this->reportCall(1, 101, 'call.started', ['startMs' => PHP_INT_MAX, 'durationMs' => PHP_INT_MAX, 'system' => $deep, 'talkerAlias' => str_repeat('x', 5000)]);
        $this->switchboard->channelData('home', ['type' => 'snapshot', 'statuses' => array_map(fn (int $key): array => ['channelName' => $deep] + $this->channel((string) $key, 'CONTROL'), range(1, 300))]);
        $this->switchboard->channelData('home', ['type' => 'channel.status', 'status' => $this->channel('more', 'CONTROL')]);

        $call = $connection->messages('call')[0]['call'];
        $this->assertSame([null, 200], [$call['system'], strlen($call['from']['alias'])]);

        // Browsers that connect later get all of it
        $this->switchboard->addClient(new ConsoleClient(2, $later = new FakeConnection));
        $this->assertCount(200, $later->messages('ready')[0]['instances'][0]['channels']);
        $this->switchboard->setOnline('home', false);
        $calls = $connection->messages('call');
        $this->assertFalse(end($calls)['call']['active']);
    }

    public function test_calls_that_never_end_do_not_pile_up(): void
    {
        foreach (range(1, 600) as $key) {
            $this->reportCall($key, 1000 + $key, 'call.started');
        }

        [, $connection] = $this->client([], allCalls: true);
        $calls = $connection->messages('calls')[0]['calls'];
        $this->assertSame([500, 1101, 1600], [count($calls), $calls[0]['to']['value'], $calls[499]['to']['value']]);
    }

    private function completeCall(int $key, int $talkgroup, bool $encrypted = false): void
    {
        $this->reportCall($key, $talkgroup, 'call.started', ['encrypted' => $encrypted]);
        $this->reportCall($key, $talkgroup, 'call.ended', ['state' => 'COMPLETE', 'encrypted' => $encrypted]);
    }

    /**
     * @param  list<string>  $talkgroups
     * @return array{ConsoleClient, FakeConnection}
     */
    private function client(array $talkgroups, bool $allCalls = false): array
    {
        $connection = new FakeConnection;
        $client = new ConsoleClient(1, $connection);
        $this->switchboard->addClient($client);
        $this->switchboard->subscribe($client, array_fill_keys($talkgroups, true), $allCalls);

        return [$client, $connection];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function reportCall(int $key, int $talkgroup, string $type, array $extra = []): void
    {
        $this->report('home', $key, $talkgroup, $type, $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function report(string $instanceId, int $key, int $talkgroup, string $type, array $extra = []): void
    {
        $this->switchboard->callData($instanceId, ['type' => $type, 'call' => $extra + [
            'callKey' => $key, 'state' => 'ACTIVE', 'protocol' => 'APCO25', 'aliasList' => $instanceId === 'home' ? 'Demo' : 'North',
            'to' => ['value' => $talkgroup, 'form' => 'TALKGROUP', 'formatted' => (string) $talkgroup],
        ]]);
    }

    /**
     * A second sdrtrunk, whose alias list has the fire talkgroup under another number too.
     */
    private function connectNorth(string $system): void
    {
        $this->switchboard->setInstance('home', 'Home', $system === 'instance:north' ? null : $system);
        $this->switchboard->setInstance('north', 'North', $system);
        $this->switchboard->setOnline('north', true);
        $this->switchboard->setIndex('north', new TalkgroupIndex([
            (new Talkgroup)->forceFill(['id' => 'north-fire', 'alias_list' => 'North', 'identifiers' => [['protocol' => 'APCO25', 'value' => 101]]]),
            (new Talkgroup)->forceFill(['id' => 'north-ems', 'alias_list' => 'North', 'identifiers' => [['protocol' => 'APCO25', 'value' => 102]]]),
        ]));
    }

    /**
     * @param  list<int>  $sequences
     */
    private function sendAudioFrom(string $instanceId, int $key, int $now, array $sequences): void
    {
        foreach ($sequences as $sequence) {
            $this->switchboard->audioPacket($instanceId, new AudioPacket($key, $sequence, "{$instanceId} {$sequence}"), $now);
        }

        $this->switchboard->sendAudio();
    }

    /**
     * @return array<int, array<string, mixed>> the last that was sent of each call, by id
     */
    private function latestCalls(FakeConnection $connection): array
    {
        return array_column(array_column($connection->messages('call'), 'call'), null, 'id');
    }

    /**
     * @return list<array{int, int}> the first sequence number and the number of packets of each audio message
     */
    private function batches(FakeConnection $connection): array
    {
        return array_map(fn (string $message): array => array_values(unpack('x5/nsequence/Ccount', $message)), $connection->binary);
    }

    private function sendAudio(int $key, int ...$sequences): void
    {
        foreach ($sequences as $sequence) {
            $this->switchboard->audioPacket('home', new AudioPacket($key, $sequence, "packet {$sequence}"));
        }

        $this->switchboard->sendAudio();
    }

    /**
     * @return array<string, mixed>
     */
    private function channel(string $key, string $state, string $type = 'STANDARD'): array
    {
        return ['key' => $key, 'channelType' => $type, 'channelName' => 'Control', 'state' => $state];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function reportEvent(array $changes = [], int $now = 0): void
    {
        $this->switchboard->eventData('home', ['type' => 'event.updated', 'event' => $changes + [
            'eventKey' => 1,
            'type' => 'CALL_GROUP_ENCRYPTED',
            'startMs' => 1000,
            'durationMs' => 0,
            'protocol' => 'APCO25',
            'frequency' => 413150000,
            'timeslot' => -1,
            'to' => ['value' => 101, 'formatted' => '101', 'form' => 'TALKGROUP'],
            'from' => null,
            'patchedTalkgroups' => [],
            'aliasList' => 'Demo',
            'details' => 'PHASE 1 CHANNEL GRANT PRI4 ENCRYPTED CIRCUIT',
        ]], $now);
    }
}
