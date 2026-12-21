<?php

namespace App\Actions\Instances;

use App\Models\Instance;
use App\Models\Talkgroup;
use App\Relay\RelayControl;
use App\Sdrtrunk\Alias;
use App\Sdrtrunk\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SyncTalkgroups
{
    public function __construct(private readonly RelayControl $relay) {}

    /**
     * Make an instance's talkgroups match the aliases in its sdrtrunk.
     *
     * Console cards refer to talkgroups by our own id, so an alias has to keep the same row when it is renamed,
     * renumbered or comes back after another playlist was loaded, and must never take over the row of a different one.
     *
     * @return int the number of talkgroups sdrtrunk has
     *
     * @throws ApiException when sdrtrunk can't be read, in which case nothing changes
     */
    public function sync(Instance $instance): int
    {
        $client = $instance->client();
        $version = $client->version();
        $aliases = collect($client->aliases())->filter(fn (Alias $alias): bool => $alias->talkgroups !== []);

        DB::transaction(function () use ($instance, $version, $aliases): void {
            $unclaimed = $instance->talkgroups()->get()->keyBy('id');
            $unmatched = $aliases;

            // The closest matches are claimed first
            foreach ([$this->isSame(...), $this->isEdited(...), $this->isReturning(...)] as $matches) {
                $unmatched = $unmatched->reject(function (Alias $alias) use ($unclaimed, $matches): bool {
                    $talkgroup = $unclaimed->first(fn (Talkgroup $talkgroup): bool => $matches($talkgroup, $alias));

                    if ($talkgroup === null) {
                        return false;
                    }

                    $unclaimed->forget($talkgroup->id);
                    $talkgroup->fill($this->attributes($alias))->save();

                    return true;
                });
            }

            $unmatched->each(fn (Alias $alias) => $instance->talkgroups()->create($this->attributes($alias)));

            $this->markRemoved($unclaimed);
            $this->linkLayout($instance);

            $instance->forceFill(['sdrtrunk_version' => $version, 'directory_synced_at' => now()])->save();
        });

        $this->relay->instancesChanged();

        return $aliases->count();
    }

    /**
     * Link the cards of an imported console layout to talkgroups, by what the desktop console knew about them. From
     * then on a card keeps its talkgroup, also when that is renamed.
     */
    private function linkLayout(Instance $instance): void
    {
        // Read again, as the layout can have been imported since this sync began
        $current = Instance::query()->lockForUpdate()->find($instance->id);
        $layout = $current?->console_layout;

        if ($current === null || $layout === null) {
            return;
        }

        $talkgroups = $instance->talkgroups()->current()->get()
            ->groupBy(fn (Talkgroup $talkgroup): string => $talkgroup->alias_list."\0".$talkgroup->name);

        foreach ($layout as &$group) {
            foreach ($group['cards'] as &$card) {
                $card['talkgroup'] ??= $talkgroups->get($card['list']."\0".$card['name'])?->first(
                    fn (Talkgroup $talkgroup): bool => collect($talkgroup->identifiers)->contains(
                        fn (array $identifier): bool => ($identifier['protocol'] ?? null) === $card['protocol'] && ($identifier['value'] ?? null) === $card['number'],
                    ),
                )?->id;
            }
            unset($card);
        }
        unset($group);

        $current->forceFill(['console_layout' => $layout])->save();
    }

    private function isSame(Talkgroup $talkgroup, Alias $alias): bool
    {
        return $talkgroup->alias_id === $alias->id && $this->isReturning($talkgroup, $alias);
    }

    /**
     * Same id with either the name or the talkgroups unchanged. When both differ, the id belongs to an alias of
     * another playlist.
     */
    private function isEdited(Talkgroup $talkgroup, Alias $alias): bool
    {
        return $talkgroup->alias_id === $alias->id
            && ($this->hasSameName($talkgroup, $alias) || $talkgroup->identifiers == $alias->talkgroups);
    }

    /**
     * Same name and talkgroups under another id.
     */
    private function isReturning(Talkgroup $talkgroup, Alias $alias): bool
    {
        return $this->hasSameName($talkgroup, $alias) && $talkgroup->identifiers == $alias->talkgroups;
    }

    private function hasSameName(Talkgroup $talkgroup, Alias $alias): bool
    {
        return $talkgroup->alias_list === $alias->list && $talkgroup->name === $alias->name;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Alias $alias): array
    {
        return [
            'alias_id' => $alias->id,
            'alias_list' => $alias->list,
            'name' => $alias->name,
            'alias_group' => $alias->group,
            'color' => $alias->color,
            'icon' => $alias->icon,
            'identifiers' => $alias->talkgroups,
            'numbers' => $alias->numbers(),
            'removed_at' => null,
        ];
    }

    /**
     * Removed talkgroups are kept, so that the cards that refer to them can show as unlinked.
     *
     * @param  Collection<string, Talkgroup>  $talkgroups
     */
    private function markRemoved(Collection $talkgroups): void
    {
        $talkgroups
            ->filter(fn (Talkgroup $talkgroup): bool => $talkgroup->removed_at === null)
            ->each(fn (Talkgroup $talkgroup) => $talkgroup->update(['removed_at' => now()]));
    }
}
