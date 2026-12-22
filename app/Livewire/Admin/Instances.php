<?php

namespace App\Livewire\Admin;

use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Relay\RelayControl;
use App\Sdrtrunk\ApiClient;
use App\Sdrtrunk\ApiException;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('sdrtrunk')]
class Instances extends Component
{
    /** The instance being edited, or null when adding one */
    #[Locked]
    public ?string $editingId = null;

    public string $name = '';

    /** Shared by the sdrtrunks that listen to the same radio system at different sites */
    public string $radioSystem = '';

    public string $url = '';

    public string $token = '';

    /** Why the last connection test failed. Offers to save anyway. */
    #[Locked]
    public ?string $testError = null;

    /**
     * Every request to this component, including actions, requires the admin role.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    /**
     * @return Collection<int, Instance>
     */
    #[Computed]
    public function instances(): Collection
    {
        return Instance::query()
            ->withCount(['talkgroups' => fn ($query) => $query->whereNull('removed_at')])
            ->orderBy('name')
            ->get();
    }

    /**
     * The radio systems already named, to pick from.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function radioSystems(): array
    {
        return $this->instances()
            ->flatMap(fn (Instance $instance): array => filled($instance->radio_system) ? [$instance->radio_system] : [])
            ->unique(fn (string $name): string => mb_strtolower($name))
            ->sort()
            ->values()
            ->all();
    }

    #[Computed]
    public function relayRunning(): bool
    {
        return app(RelayControl::class)->isRunning();
    }

    public function add(): void
    {
        $this->openForm(null);
    }

    public function edit(string $instanceId): void
    {
        $this->openForm(Instance::findOrFail($instanceId));
    }

    /**
     * Add or change an instance, after checking that sdrtrunk accepts the address and token.
     */
    public function save(RelayControl $relay, bool $withoutTest = false): void
    {
        $this->url = rtrim(trim($this->url), '/');
        $this->token = trim($this->token);
        $this->radioSystem = trim($this->radioSystem);
        $this->testError = null;

        $instance = $this->editingId === null ? new Instance : Instance::findOrFail($this->editingId);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'radioSystem' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'string', 'max:255', 'url:http,https', 'regex:#^https?://[^/?\#@]+$#i'],
            // The stored token is never sent to another address than the one it was entered for
            'token' => [$instance->url === $this->url ? 'nullable' : 'required', 'string', 'max:1000'],
        ], [
            'token.required' => $this->editingId === null ? __('Enter the API token.') : __('Enter the token again, because the address changed.'),
            'url.regex' => __('Enter only the address and port, for example http://10.0.0.5:8080.'),
        ]);

        $token = $this->token !== '' ? $this->token : $instance->api_token;

        if (! $withoutTest) {
            try {
                $client = new ApiClient($this->url, $token);
                $client->version();
                $client->checkAliases();
            } catch (ApiException $e) {
                $this->testError = $e->getMessage();

                return;
            }
        }

        $instance->fill([
            'name' => $this->name,
            // Spelled as it already is, so that the sdrtrunks of a system show it the same way
            'radio_system' => $this->radioSystem === '' ? null : (collect($this->radioSystems())->first(fn (string $name): bool => mb_strtolower($name) === mb_strtolower($this->radioSystem)) ?? $this->radioSystem),
            'url' => $this->url,
            'api_token' => $token,
        ])->save();
        $relay->instancesChanged();

        Flux::modal('instance')->close();
        Flux::toast(variant: 'success', text: __(':name saved.', ['name' => $instance->name]));
        $this->reset('editingId', 'name', 'radioSystem', 'url', 'token');
    }

    public function setEnabled(string $instanceId, bool $enabled, RelayControl $relay): void
    {
        $instance = Instance::findOrFail($instanceId);
        $instance->update(['enabled' => $enabled]);
        $relay->instancesChanged();

        Flux::toast(variant: 'success', text: $enabled
            ? __(':name has been enabled.', ['name' => $instance->name])
            : __(':name has been disabled.', ['name' => $instance->name]));
    }

    /**
     * Copy the aliases again now, rather than when sdrtrunk next reports a change.
     */
    public function sync(string $instanceId): void
    {
        SyncDirectory::dispatch(Instance::findOrFail($instanceId)->id);

        Flux::toast(text: __('Updating the talkgroups.'));
    }

    /**
     * Remove an instance and its talkgroups.
     */
    public function delete(string $instanceId, RelayControl $relay): void
    {
        $instance = Instance::findOrFail($instanceId);
        $instance->delete();
        $relay->instancesChanged();

        Flux::toast(variant: 'success', text: __(':name has been removed.', ['name' => $instance->name]));
    }

    private function openForm(?Instance $instance): void
    {
        $this->resetValidation();
        $this->reset('token', 'testError');
        $this->editingId = $instance?->id;
        $this->name = $instance->name ?? '';
        $this->radioSystem = $instance->radio_system ?? '';
        $this->url = $instance->url ?? '';

        Flux::modal('instance')->show();
    }
}
