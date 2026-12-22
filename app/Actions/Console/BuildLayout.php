<?php

namespace App\Actions\Console;

use App\Models\ConsoleLayout;
use App\Models\Talkgroup;
use App\Models\User;

/**
 * The layout that an operator chose, or the one that everybody starts with, with their settings. Phones have their own,
 * see {@see User::consoleSettings()}.
 */
class BuildLayout
{
    public function __construct(private readonly BuildDefaultLayout $defaultLayout) {}

    /**
     * @return array{id: string|null, name: string|null, columns: list<int>|null, groups: array<int, array<string, mixed>>, settings: array<string, mixed>|null, saved: array<int, array{id: string, name: string}>}
     */
    public function build(User $user, bool $phone): array
    {
        $settings = $user->consoleSettings($phone);
        $saved = $user->consoleLayouts()->orderBy('name')->get();
        $layout = $saved->firstWhere('id', $settings['layout'] ?? null);

        return [
            'id' => $layout?->id,
            'name' => $layout?->name,
            'columns' => $layout?->columns,
            'groups' => $layout ? $this->groups($layout) : $this->defaultLayout->build()['groups'],
            'settings' => $settings,
            'saved' => $saved->map(fn (ConsoleLayout $layout): array => ['id' => $layout->id, 'name' => $layout->name])->values()->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function groups(ConsoleLayout $layout): array
    {
        $talkgroups = Talkgroup::query()
            ->with('instance')
            ->whereIn('id', array_merge(...array_column($layout->groups, 'cards')))
            ->get()
            ->keyBy('id');

        return array_map(fn (array $group): array => [
            ...$group,
            'cards' => collect($group['cards'])
                ->map(fn (string $id): ?Talkgroup => $talkgroups->get($id))
                ->filter()
                ->map(fn (Talkgroup $talkgroup): array => ['talkgroup' => $talkgroup->forConsole()])
                ->values()
                ->all(),
        ], $layout->groups);
    }
}
