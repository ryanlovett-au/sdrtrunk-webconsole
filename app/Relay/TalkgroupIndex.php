<?php

namespace App\Relay;

use App\Models\Talkgroup;
use App\Sdrtrunk\Call;

/**
 * Finds the directory entries of a call, for one sdrtrunk.
 *
 * sdrtrunk names the alias of a call but doesn't identify it, so this repeats sdrtrunk's own lookup, in the same order
 * of preference, on the talkgroup numbers.
 */
class TalkgroupIndex
{
    /** @var array<string, string> talkgroup ids by alias list, protocol and fully qualified address */
    private array $qualified = [];

    /** @var array<string, string> talkgroup ids by alias list, protocol, number and timeslot, where 0 is any timeslot */
    private array $numbers = [];

    /** @var array<string, true> the alias lists there are */
    private array $lists = [];

    /** @var array<string, list<array{int, int, string}>> first and last number and talkgroup id, by alias list and protocol */
    private array $ranges = [];

    /**
     * @param  iterable<Talkgroup>  $talkgroups
     */
    public function __construct(iterable $talkgroups = [])
    {
        foreach ($talkgroups as $talkgroup) {
            $this->lists[$talkgroup->alias_list] = true;

            foreach ($talkgroup->identifiers as $identifier) {
                $this->add($talkgroup, $identifier);
            }
        }
    }

    /**
     * The talkgroup that was called, followed by those patched to it.
     *
     * @param  bool  $anyList  for a call that another sdrtrunk of the radio system heard, whose alias lists can differ
     * @return list<string> talkgroup ids
     */
    public function match(Call $call, bool $anyList = false): array
    {
        return array_values(array_unique(array_filter($this->matchEach($call, $anyList))));
    }

    /**
     * The talkgroup that was called, followed by those patched to it, with null for each that isn't in the directory.
     *
     * @return list<string|null> talkgroup ids
     */
    public function matchEach(Call $call, bool $anyList = false): array
    {
        if (! $call->toTalkgroup) {
            return [];
        }

        $called = [['value' => $call->toValue, 'fullyQualified' => $call->toFullyQualified], ...$call->patched];

        return array_map(
            fn (array $talkgroup): ?string => $this->find($call, $talkgroup['value'], $talkgroup['fullyQualified'], $anyList),
            $called,
        );
    }

    private function find(Call $call, ?int $number, ?string $address, bool $anyList): ?string
    {
        if ($call->aliasList !== null && ! $anyList) {
            return $this->findIn($call->aliasList, $call, $number, $address);
        }

        // An encrypted call doesn't always say which alias list applies. Any will do, unless they disagree.
        $ids = array_filter(array_map(
            fn (string|int $list): ?string => $this->findIn((string) $list, $call, $number, $address),
            array_keys($this->lists),
        ));

        return count($ids) === 1 ? reset($ids) : null;
    }

    private function findIn(string $aliasList, Call $call, ?int $number, ?string $address): ?string
    {
        $scope = $this->scope($aliasList, (string) $call->protocol);

        // A fully qualified talkgroup belongs to another system, where the same number is a different talkgroup
        if ($address !== null) {
            return $this->qualified["{$scope}/{$address}"] ?? null;
        }

        if ($number === null) {
            return null;
        }

        $id = $this->numbers["{$scope}/{$number}/{$call->timeslot}"] ?? $this->numbers["{$scope}/{$number}/0"] ?? null;

        if ($id !== null) {
            return $id;
        }

        foreach ($this->ranges[$scope] ?? [] as [$first, $last, $id]) {
            if ($number >= $first && $number <= $last) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $identifier
     */
    private function add(Talkgroup $talkgroup, array $identifier): void
    {
        $scope = $this->scope($talkgroup->alias_list, (string) ($identifier['protocol'] ?? ''));

        if (isset($identifier['min'], $identifier['max'])) {
            $this->ranges[$scope][] = [(int) $identifier['min'], (int) $identifier['max'], $talkgroup->id];

            return;
        }

        $number = (int) ($identifier['value'] ?? 0);

        if (isset($identifier['wacn'], $identifier['system'])) {
            $this->qualified["{$scope}/{$identifier['wacn']}.{$identifier['system']}.{$number}"] = $talkgroup->id;
        } elseif (($identifier['mcc'] ?? 0) > 0) {
            // A TETRA talkgroup limited to one network. sdrtrunk doesn't say which network a call was on, and matching
            // any network would be wrong, so these never match.
            return;
        } else {
            $this->numbers["{$scope}/{$number}/".(int) ($identifier['timeslot'] ?? 0)] = $talkgroup->id;
        }
    }

    private function scope(string $aliasList, string $protocol): string
    {
        return "{$aliasList}/{$protocol}";
    }
}
