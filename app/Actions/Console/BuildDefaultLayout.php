<?php

namespace App\Actions\Console;

use App\Models\Instance;
use App\Models\Talkgroup;
use Illuminate\Support\Collection;

class BuildDefaultLayout
{
    /**
     * A layout with a card for every talkgroup. The groups of an imported desktop console come first, in their own
     * order. The other talkgroups are grouped as the aliases are in sdrtrunk, for each radio system.
     *
     * The sdrtrunks of a radio system share their talkgroups, so a talkgroup that more than one of them has gets one
     * card.
     *
     * What operators see until they save a layout of their own.
     *
     * @return array{groups: array<int, array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}>}
     */
    public function build(): array
    {
        $all = Talkgroup::query()
            ->current()
            ->with('instance')
            ->whereHas('instance', fn ($query) => $query->where('enabled', true))
            ->get()
            ->sortBy(fn (Talkgroup $talkgroup): string => $talkgroup->instance->name ?? '', SORT_NATURAL | SORT_FLAG_CASE)
            ->keyBy('id');

        // One of each shared talkgroup, by its key
        $talkgroups = $all->unique(fn (Talkgroup $talkgroup): string => $talkgroup->sharedKey())
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->keyBy(fn (Talkgroup $talkgroup): string => $talkgroup->sharedKey());

        $severalSystems = $all->unique(fn (Talkgroup $talkgroup): string => $talkgroup->instance?->systemKey() ?? '')->count() > 1;
        $imported = $this->importedGroups($all, $talkgroups, $severalSystems);

        $groups = $talkgroups
            // Without a radio system, by sdrtrunk as before, which keeps the settings of these groups
            ->groupBy(fn (Talkgroup $talkgroup): string => (filled($talkgroup->instance?->radio_system) ? $talkgroup->instance->systemKey() : $talkgroup->instance_id).'/'.$talkgroup->alias_group)
            ->map(function (Collection $members, string $key) use ($severalSystems): array {
                $first = $members->firstOrFail();

                return $this->group($key, $first->alias_group, $first->instance, $members, $severalSystems);
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return ['groups' => [...$imported, ...$groups->values()]];
    }

    /**
     * Takes the talkgroups that it places out of the collection of those still to place.
     *
     * @param  Collection<string, Talkgroup>  $all  by id
     * @param  Collection<string, Talkgroup>  $talkgroups  still to place, by shared key
     * @return list<array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}>
     */
    private function importedGroups(Collection $all, Collection $talkgroups, bool $severalSystems): array
    {
        $groups = [];
        $instances = $all->pluck('instance')->filter()->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        foreach ($instances as $instance) {
            foreach ($instance->console_layout ?? [] as $index => $group) {
                $members = array_filter(array_map(
                    fn (array $card): ?Talkgroup => $talkgroups->pull($all->get($card['talkgroup'] ?? '')?->sharedKey() ?? ''),
                    $group['cards'],
                ));

                if ($members !== []) {
                    $groups[] = $this->group("{$instance->id}/imported/{$index}", $group['name'], $instance, new Collection($members), $severalSystems);
                }
            }
        }

        return $groups;
    }

    /**
     * @param  Collection<array-key, Talkgroup>  $talkgroups
     * @return array{id: string, name: string, cards: array<int, array{talkgroup: array<string, mixed>}>}
     */
    private function group(string $id, ?string $name, ?Instance $instance, Collection $talkgroups, bool $severalSystems): array
    {
        $name = filled($name) ? $name : 'Other';

        return [
            'id' => $id,
            'name' => $severalSystems ? "{$name} – {$instance?->systemName()}" : $name,
            'cards' => $talkgroups->map(fn (Talkgroup $talkgroup): array => ['talkgroup' => $talkgroup->forConsole()])->values()->all(),
        ];
    }
}
