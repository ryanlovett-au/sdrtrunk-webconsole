<?php

namespace App\Livewire\Admin;

use App\Actions\Talkgroups\SaveAliasChanges;
use App\Models\Instance;
use App\Sdrtrunk\AliasSheet;
use App\Sdrtrunk\ApiException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The talkgroup editor: sdrtrunk's aliases as a spreadsheet, edited in the browser and saved to sdrtrunk. The rows
 * are read from sdrtrunk when the page opens rather than kept here, so that they are always what sdrtrunk has.
 *
 * @phpstan-import-type Row from AliasSheet
 * @phpstan-import-type Change from SaveAliasChanges
 * @phpstan-import-type Result from SaveAliasChanges
 */
#[Title('Talkgroups')]
class Talkgroups extends Component
{
    /** Permission that the sdrtrunk account needs to change aliases */
    public const string WRITE_PERMISSION = 'playlist.write';

    private const int MAX_CHANGES = 5000;

    #[Url]
    public string $instance = '';

    /**
     * Every request to this component, including actions, requires the admin role.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(): void
    {
        if ($this->selected() === null) {
            $this->instance = (string) $this->instances()->first()?->id;
        }
    }

    /**
     * @return Collection<int, Instance>
     */
    #[Computed]
    public function instances(): Collection
    {
        return Instance::query()->orderBy('name')->get();
    }

    /**
     * The aliases as sdrtrunk has them now.
     *
     * @return array{rows: list<Row>, writable: bool, error: string|null}
     */
    #[Renderless]
    public function load(): array
    {
        $instance = $this->selected();

        if ($instance === null) {
            return ['rows' => [], 'writable' => false, 'error' => __('Add sdrtrunk first.')];
        }

        try {
            $client = $instance->client();

            return [
                'rows' => array_map(AliasSheet::row(...), $client->aliasRecords()),
                'writable' => in_array(self::WRITE_PERMISSION, $client->permissions(), true),
                'error' => null,
            ];
        } catch (ApiException $e) {
            return ['rows' => [], 'writable' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  array<mixed>  $changes
     * @return list<Result>
     */
    #[Renderless]
    public function save(array $changes): array
    {
        $instance = $this->selected() ?? abort(404);

        /** @var array{changes: list<Change>} $valid */
        $valid = Validator::make(['changes' => $changes], [
            'changes' => ['required', 'list', 'max:'.self::MAX_CHANGES],
            'changes.*.key' => ['required', 'string', 'max:64'],
            'changes.*.id' => ['present', 'nullable', 'integer', 'min:1'],
            'changes.*.values' => ['present', 'array:'.implode(',', AliasSheet::COLUMNS)],
            'changes.*.values.*' => ['nullable', 'string', 'max:1000'],
            'changes.*.delete' => ['required', 'boolean'],
        ])->validate();

        $changes = array_map(fn (array $change): array => [
            'key' => $change['key'],
            'id' => $change['id'],
            'values' => array_map(strval(...), $change['values']),
            'delete' => (bool) $change['delete'],
        ], $valid['changes']);

        return app(SaveAliasChanges::class)($instance, $changes);
    }

    private function selected(): ?Instance
    {
        return $this->instances()->firstWhere('id', $this->instance);
    }
}
