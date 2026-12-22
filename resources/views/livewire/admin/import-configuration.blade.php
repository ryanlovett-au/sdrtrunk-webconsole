<section class="w-full max-w-2xl">
    <div class="mb-6">
        <flux:heading size="xl" level="1">{{ __('Import configuration') }}</flux:heading>
        <flux:subheading>{{ __('Set up :name with a configuration from another computer.', ['name' => $instance->name]) }}</flux:subheading>
    </div>

    @if ($steps !== null)
        <ul class="mb-6 space-y-3" data-test="import-steps">
            @foreach ($steps as $step)
                <li class="flex items-start gap-3">
                    @if ($step['status'] === 'done')
                        <flux:icon.check-circle class="size-5 shrink-0 text-green-600 dark:text-green-400" :aria-label="__('Done')" />
                    @elseif ($step['status'] === 'skipped')
                        <flux:icon.minus-circle class="size-5 shrink-0 text-zinc-400" :aria-label="__('Left out')" />
                    @else
                        <flux:icon.x-circle class="size-5 shrink-0 text-red-600 dark:text-red-400" :aria-label="__('Failed')" />
                    @endif
                    <flux:text>{{ $step['text'] }}</flux:text>
                </li>
            @endforeach
        </ul>

        <flux:text class="mb-6">{{ __('The talkgroups follow in a few seconds. To hear P25 calls, sdrtrunk also needs the JMBE library, which can only be set up on the radio machine: Settings, Audio Codecs.') }}</flux:text>

        <flux:button variant="primary" :href="route('admin.instances')" wire:navigate>{{ __('Back to sdrtrunk') }}</flux:button>
    @else
        <form wire:submit="import" class="space-y-6">
            <div>
                <flux:input type="file" wire:model="file" accept=".zip,application/zip" :label="__('Configuration file')" :description="__('The zip file made with File, Export Configuration in the Radio Console build of sdrtrunk.')" />
                <flux:text size="sm" class="mt-2" wire:loading wire:target="file">{{ __('Reading the file…') }}</flux:text>
            </div>

            @if ($this->export)
                @php($selected = $this->export->playlists[$playlist] ?? null)

                @if (count($this->export->playlists) > 1)
                    <flux:select wire:model.live="playlist" :label="__('Playlist')">
                        @foreach ($this->export->playlists as $option)
                            <flux:select.option :value="$option->name">{{ $option->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                @if ($selected)
                    <flux:input wire:model="name" :label="__('Name for the new playlist')" :description="__('Has :channels and :aliases.', ['channels' => trans_choice(':count channel|:count channels', $selected->channels), 'aliases' => trans_choice(':count alias|:count aliases', $selected->aliases)])" required />

                    @if ($selected->scripts > 0)
                        <flux:callout variant="danger" icon="exclamation-triangle" :heading="trans_choice('This playlist runs a program on the radio machine|This playlist runs programs on the radio machine in :count places', $selected->scripts, ['count' => $selected->scripts])" :text="__('This happens whenever certain talkgroups or radios are heard. Only import it if you know who made the file and what it runs.')" />
                        <flux:field variant="inline">
                            <flux:checkbox wire:model="allowScripts" />
                            <flux:label>{{ __('I trust these programs') }}</flux:label>
                            <flux:error name="allowScripts" />
                        </flux:field>
                    @endif

                    @if ($selected->streams > 0)
                        <flux:callout icon="signal" :text="trans_choice('It sends calls to :count streaming service, which starts right away if it is turned on in the playlist.|It sends calls to :count streaming services, which start right away if they are turned on in the playlist.', $selected->streams, ['count' => $selected->streams])" />
                    @endif

                    @if ($this->export->tuners !== [])
                        <flux:checkbox wire:model="withTuners" :label="__('Tuner settings')" :description="__(':types. Applied when sdrtrunk has one tuner of the same type. Its frequency correction and bias-T stay as they are.', ['types' => collect($this->export->tuners)->map(fn ($tuner) => \App\Actions\Instances\ImportConfiguration::tunerLabel((string) ($tuner['type'] ?? '')))->unique()->implode(', ')])" />
                    @endif

                    @if ($selected->layout !== [])
                        <flux:checkbox wire:model="withLayout" :label="__('Console layout')" :description="__(':cards in :groups. Becomes the standard layout that everyone starts with. Volume and mute settings are not imported.', ['cards' => trans_choice(':count card|:count cards', $selected->cards()), 'groups' => trans_choice(':count group|:count groups', count($selected->layout))])" />
                    @endif

                    <flux:input wire:model="token" type="password" autocomplete="off" :label="__('Admin API token')" :description="__('From an sdrtrunk account with the Admin role. Needs :permissions. It is used for this import only and is not saved.', ['permissions' => implode(', ', \App\Actions\Instances\ImportConfiguration::permissions($this->export->tuners !== []))])" required />

                    @if ($this->sendsTokenUnencrypted)
                        <flux:callout variant="warning" icon="lock-open" :heading="__('The address starts with http')" :text="__('Only continue if the link to the radio machine is a VPN. Otherwise the token can be read on the way.')" />
                    @endif

                    <flux:callout icon="information-circle" :text="__('The channels that are running now stop, and those of the new playlist that start automatically take their place. The current playlist is kept in sdrtrunk.')" />
                @endif
            @endif

            @if ($importError)
                <flux:callout variant="danger" icon="x-circle" :heading="__('The import failed')" :text="$importError" />
            @endif

            <div class="flex gap-2">
                <flux:spacer />
                <flux:button variant="ghost" :href="route('admin.instances')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" :disabled="! $this->export">{{ __('Import') }}</flux:button>
            </div>
        </form>
    @endif
</section>
