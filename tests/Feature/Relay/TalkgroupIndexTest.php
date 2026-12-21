<?php

namespace Tests\Feature\Relay;

use App\Models\Talkgroup;
use App\Relay\TalkgroupIndex;
use App\Sdrtrunk\Call;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TalkgroupIndexTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $call
     * @param  list<string>  $expected
     */
    #[DataProvider('calls')]
    public function test_calls_are_matched_as_sdrtrunk_does(array $call, array $expected): void
    {
        $index = new TalkgroupIndex([
            $this->talkgroup('fire', ['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => 101]),
            $this->talkgroup('range', ['type' => 'talkgroupRange', 'protocol' => 'APCO25', 'min' => 100, 'max' => 199]),
            $this->talkgroup('dmr', ['type' => 'talkgroup', 'protocol' => 'DMR', 'value' => 9]),
            $this->talkgroup('dmr-ts2', ['type' => 'dmrTimeslotTalkgroup', 'protocol' => 'DMR', 'value' => 9, 'timeslot' => 2]),
            $this->talkgroup('roaming', ['type' => 'p25FullyQualifiedTalkgroup', 'protocol' => 'APCO25', 'wacn' => 781, 'system' => 5, 'value' => 101]),
            $this->talkgroup('other-list', ['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => 101], 'Other'),
            $this->talkgroup('tetra', ['type' => 'tetraTalkgroup', 'protocol' => 'TETRA', 'value' => 7, 'mcc' => 505, 'mnc' => 1]),
        ]);

        $this->assertSame($expected, $index->match(Call::fromArray($call + ['callKey' => 1, 'protocol' => 'APCO25', 'aliasList' => 'Demo'])));
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function calls(): array
    {
        $to = fn (int $value, ?string $address = null, string $form = 'TALKGROUP'): array => ['to' => ['value' => $value, 'form' => $form, 'fullyQualified' => $address]];

        return [
            'exact number before range' => [$to(101), ['fire']],
            'range' => [$to(150), ['range']],
            'unknown number' => [$to(500), []],
            'another protocol' => [$to(101) + ['protocol' => 'NBFM'], []],
            'another alias list' => [$to(101) + ['aliasList' => 'Other'], ['other-list']],
            'no alias list, and two that have it' => [$to(101) + ['aliasList' => null], []],
            'no alias list, and one that has it' => [$to(150) + ['aliasList' => null], ['range']],
            'timeslot' => [$to(9) + ['protocol' => 'DMR', 'timeslot' => 2], ['dmr-ts2']],
            'other timeslot' => [$to(9) + ['protocol' => 'DMR', 'timeslot' => 1], ['dmr']],
            'fully qualified' => [$to(101, '781.5.101'), ['roaming']],
            'fully qualified on another system' => [$to(101, '781.6.101'), []],
            'patch' => [$to(900, null, 'PATCH_GROUP') + ['patchedTalkgroups' => [['value' => 101], ['value' => 150], ['value' => 151]]], ['fire', 'range']],
            'call to a radio' => [$to(101, null, 'RADIO'), []],
            'call without a talkgroup' => [['to' => null], []],
            'talkgroup of one TETRA network' => [$to(7) + ['protocol' => 'TETRA'], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $identifier
     */
    private function talkgroup(string $id, array $identifier, string $list = 'Demo'): Talkgroup
    {
        return (new Talkgroup)->forceFill(['id' => $id, 'alias_list' => $list, 'identifiers' => [$identifier]]);
    }
}
