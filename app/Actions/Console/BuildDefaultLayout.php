<?php

namespace App\Actions\Console;

use App\Models\Instance;
use App\Models\Talkgroup;
use Illuminate\Support\Collection;

class BuildDefaultLayout
{
    /**
     * A layout with a card for every talkgroup. The groups of an imported desktop console come first, in their own
     * order. The other talkgroups are grouped as the aliases are in sdrtrunk.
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
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->keyBy('id');

        $severalInstances = $talkgroups->unique('instance_id')->count() > 1;
        $imported = $this->importedGroups($talkgroups, $severalInstances);

        $groups = $talkgroups
            ->groupBy(fn (Talkgroup $talkgroup): string => $talkgroup->instance_id.'/'.$talkgroup->alias_group)
            ->map(function (Collection $members, string $key) use ($severalInstances): array {
                $first = $members->firstOrFail();

                return $this->group($key, $first->alias_group, $first->instance, $members, $severalInstances);
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return ['groups' => [...$imported, ...$groups->values()]];
    }

    /**
     * Takes the talkgroups that it places out of the collection.
     *
     * @param  Collection<string, Talkgroup>  $talkgroups
     * @return list<array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}>
     */
    private function importedGroups(Collection $talkgroups, bool $severalInstances): array
    {
        $groups = [];
        $instances = $talkgroups->pluck('instance')->filter()->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        foreach ($instances as $instance) {
            foreach ($instance->console_layout ?? [] as $index => $group) {
                $members = array_filter(array_map(
                    fn (array $card): ?Talkgroup => $talkgroups->pull($card['talkgroup'] ?? ''),
                    $group['cards'],
                ));

                if ($members !== []) {
                    $groups[] = $this->group("{$instance->id}/imported/{$index}", $group['name'], $instance, new Collection($members), $severalInstances);
                }
            }
        }

        return $groups;
    }

    /**
     * @param  Collection<array-key, Talkgroup>  $talkgroups
     * @return array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}
     */
    private function group(string $id, ?string $name, ?Instance $instance, Collection $talkgroups, bool $severalInstances): array
    {
        $name = filled($name) ? $name : 'Other';

        return [
            'id' => $id,
            'name' => $severalInstances ? "{$name} – {$instance?->name}" : $name,
            'cards' => $talkgroups->map(fn (Talkgroup $talkgroup): array => ['talkgroup' => [
                'id' => $talkgroup->id,
                'name' => $talkgroup->name,
                'numbers' => $talkgroup->numbers,
                'color' => $talkgroup->color,
            ]])->values()->all(),
        ];
    }
}
