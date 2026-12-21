<?php

namespace Tests\Feature\Relay;

use App\Models\Talkgroup;
use App\Relay\ConsoleClient;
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
        $this->reportCall(1, 101, 'call.updated');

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
        $this->switchboard->callData('home', ['type' => $type, 'call' => $extra + [
            'callKey' => $key, 'state' => 'ACTIVE', 'protocol' => 'APCO25', 'aliasList' => 'Demo',
            'to' => ['value' => $talkgroup, 'form' => 'TALKGROUP', 'formatted' => (string) $talkgroup],
        ]]);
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
}
