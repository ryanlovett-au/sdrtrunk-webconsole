<?php

namespace App\Actions\Console;

use App\Models\Talkgroup;
use Illuminate\Support\Collection;

class BuildDefaultLayout
{
    /**
     * A layout with a card for every talkgroup, grouped as the aliases are in sdrtrunk.
     *
     * Used until operators can make their own layouts.
     *
     * @return array{groups: array<int, array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}>}
     */
    public function build(): array
    {
        $talkgroups = Talkgroup::query()
            ->current()
            ->with('instance')
            ->whereHas('instance', fn ($query) => $query->where('enabled', true))
            ->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        $severalInstances = $talkgroups->unique('instance_id')->count() > 1;

        $groups = $talkgroups
            ->groupBy(fn (Talkgroup $talkgroup): string => $talkgroup->instance_id.'/'.$talkgroup->alias_group)
            ->map(function (Collection $members, string $key) use ($severalInstances): array {
                $first = $members->firstOrFail();
                $name = filled($first->alias_group) ? $first->alias_group : 'Other';

                return [
                    'id' => $key,
                    'name' => $severalInstances ? "{$name} – {$first->instance?->name}" : $name,
                    'cards' => $members->map(fn (Talkgroup $talkgroup): array => ['talkgroup' => [
                        'id' => $talkgroup->id,
                        'name' => $talkgroup->name,
                        'numbers' => $talkgroup->numbers,
                        'color' => $talkgroup->color,
                    ]])->values()->all(),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return ['groups' => $groups];
    }
}
