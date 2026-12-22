<?php

namespace App\Http\Controllers;

use App\Actions\Console\BuildLayout;
use App\Http\Requests\ConsoleLayoutRequest;
use App\Http\Requests\ConsoleSettingsRequest;
use App\Models\Talkgroup;
use App\Models\User;
use App\Support\Device;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The layouts of the signed-in operator, and how they set their cards. Their phones and computers each have their own
 * settings, see {@see User::consoleSettings()}.
 */
class ConsoleLayoutController extends Controller
{
    private const int MAX_LAYOUTS = 50;

    /**
     * The layout in use.
     */
    public function show(Request $request, #[CurrentUser] User $user, BuildLayout $layout): JsonResponse
    {
        return response()->json($layout->build($user, Device::isPhone($request)));
    }

    /**
     * Every talkgroup there is a card for: one of those that the sdrtrunks of a radio system share.
     */
    public function talkgroups(): JsonResponse
    {
        return response()->json(Talkgroup::query()
            ->current()
            ->with('instance')
            ->whereHas('instance', fn ($query) => $query->where('enabled', true))
            ->get()
            ->sortBy(fn (Talkgroup $talkgroup): string => $talkgroup->instance->name ?? '', SORT_NATURAL | SORT_FLAG_CASE)
            ->unique(fn (Talkgroup $talkgroup): string => $talkgroup->sharedKey())
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (Talkgroup $talkgroup): array => $talkgroup->forConsole() + ['group' => $talkgroup->alias_group])
            ->values());
    }

    public function store(ConsoleLayoutRequest $request, #[CurrentUser] User $user, BuildLayout $layout): JsonResponse
    {
        abort_if($user->consoleLayouts()->count() >= self::MAX_LAYOUTS, 422, __('You have too many layouts. Delete one first.'));

        $created = $user->consoleLayouts()->create($request->layout());
        $this->use($request, $user, $created->id);

        return response()->json($layout->build($user, Device::isPhone($request)), 201);
    }

    public function update(ConsoleLayoutRequest $request, #[CurrentUser] User $user, BuildLayout $layout, string $id): JsonResponse
    {
        $user->consoleLayouts()->findOrFail($id)->update($request->layout());
        $this->use($request, $user, $id);

        return response()->json($layout->build($user, Device::isPhone($request)));
    }

    public function destroy(Request $request, #[CurrentUser] User $user, BuildLayout $layout, string $id): JsonResponse
    {
        $user->consoleLayouts()->findOrFail($id)->delete();

        return response()->json($layout->build($user, Device::isPhone($request)));
    }

    public function settings(ConsoleSettingsRequest $request, #[CurrentUser] User $user): Response
    {
        $this->changeSettings($user, Device::isPhone($request), $request->mergeInto(...));

        return response()->noContent();
    }

    private function use(Request $request, User $user, string $layoutId): void
    {
        $this->changeSettings($user, Device::isPhone($request), fn (array $settings): array => ['layout' => $layoutId] + $settings);
    }

    /**
     * Another browser of the operator can change the settings at the same moment.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     */
    private function changeSettings(User $user, bool $phone, Closure $change): void
    {
        DB::transaction(function () use ($user, $phone, $change): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $current->forceFill([
                $phone ? 'console_phone_settings' : 'console_settings' => $change($current->consoleSettings($phone) ?? []),
            ])->save();
        });

        $user->refresh();
    }
}
