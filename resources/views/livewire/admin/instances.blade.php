<section class="w-full" wire:poll.5s.visible>
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('sdrtrunk') }}</flux:heading>
            <flux:subheading>{{ __('The sdrtrunk installations this console listens to.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="add" data-test="add-instance-button">{{ __('Add sdrtrunk') }}</flux:button>
    </div>

    @unless ($this->relayRunning)
        <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4" :heading="__('The relay is not running')" :text="__('Nothing can connect to sdrtrunk until the console:relay process is started, so the statuses below may be out of date.')" />
    @endunless

    @if ($this->instances->isEmpty())
        <flux:callout icon="signal" :heading="__('No sdrtrunk yet')">
            <flux:callout.text>{{ __('In sdrtrunk, turn on the web server, add an account with the Operator role, sign in as it once to set its password, and create an API token for it with the permissions playlist.read, playlist.write, events.read and audio.listen. Then add its address and token here.') }}</flux:callout.text>
        </flux:callout>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Address') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Talkgroups') }}</flux:table.column>
                <flux:table.column>{{ __('Version') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->instances as $instance)
                    <flux:table.row :key="$instance->id">
                        <flux:table.cell variant="strong">
                            {{ $instance->name }}
                            @if ($instance->radio_system)
                                <flux:text size="sm">{{ $instance->radio_system }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $instance->url }}</flux:table.cell>
                        <flux:table.cell class="whitespace-normal">
                            @if (! $instance->enabled)
                                <flux:badge size="sm" color="zinc" inset="top bottom">{{ __('Disabled') }}</flux:badge>
                            @else
                                <flux:badge size="sm" :color="$instance->status->color()" inset="top bottom">{{ $instance->status->label() }}</flux:badge>
                                @if ($instance->status_detail)
                                    <flux:text size="sm" class="mt-1 max-w-sm">{{ $instance->status_detail }}</flux:text>
                                @endif
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:link :href="route('admin.talkgroups', ['instance' => $instance->id])" wire:navigate>{{ $instance->talkgroups_count }}</flux:link>
                            @if ($instance->directory_synced_at)
                                <flux:text size="sm">{{ __('Updated :time', ['time' => $instance->directory_synced_at->diffForHumans()]) }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $instance->sdrtrunk_version ?? '–' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :name', ['name' => $instance->name])" />

                                <flux:menu>
                                    <flux:menu.item icon="pencil" wire:click="edit('{{ $instance->id }}')">{{ __('Edit') }}</flux:menu.item>
                                    @if ($instance->enabled)
                                        <flux:menu.item icon="arrow-path" wire:click="sync('{{ $instance->id }}')">{{ __('Update talkgroups') }}</flux:menu.item>
                                        <flux:menu.item icon="arrow-up-tray" :href="route('admin.instances.import', $instance)" wire:navigate>{{ __('Import configuration') }}</flux:menu.item>
                                        <flux:menu.item icon="no-symbol" wire:click="setEnabled('{{ $instance->id }}', false)">{{ __('Disable') }}</flux:menu.item>
                                    @else
                                        <flux:menu.item icon="signal" wire:click="setEnabled('{{ $instance->id }}', true)">{{ __('Enable') }}</flux:menu.item>
                                    @endif

                                    <flux:menu.separator />

                                    <flux:menu.item icon="trash" variant="danger" wire:click="delete('{{ $instance->id }}')" wire:confirm="{{ __('Remove :name and its talkgroups? Console cards that use them will no longer work.', ['name' => $instance->name]) }}">{{ __('Remove') }}</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif

    <flux:modal name="instance" class="md:w-lg" :dismissible="false" :escapable="false">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ $editingId ? __('Edit sdrtrunk') : __('Add sdrtrunk') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The connection is tested before it is saved.') }}</flux:text>
            </div>

            <flux:input wire:model="name" :label="__('Name')" :description="__('Usually the site it listens to.')" required />
            <flux:input wire:model="radioSystem" list="radio-systems" :label="__('Radio system')" :description="__('Enter the same name on every sdrtrunk that listens to a site of this radio system. They then share talkgroups, and a call that more than one of them hears plays once. Leave it empty when no other sdrtrunk listens to this radio system.')" />
            <datalist id="radio-systems">
                @foreach ($this->radioSystems as $option)
                    <option value="{{ $option }}"></option>
                @endforeach
            </datalist>
            <flux:input wire:model="url" :label="__('Address')" :description="__('sdrtrunk’s web server on the private link to the radio machine.')" placeholder="http://10.0.0.5:8080" required />
            <flux:input wire:model="token" type="password" autocomplete="off" :label="__('API token')" :description="$editingId ? __('Leave empty to keep the current token. When the address changes, enter it again.') : __('Needs the permissions playlist.read, events.read and audio.listen, and playlist.write to edit talkgroups.')" :required="! $editingId" />

            @if ($testError)
                <flux:callout variant="danger" icon="x-circle" :heading="__('The connection test failed')" :text="$testError" />
            @endif

            <div class="flex gap-2">
                <flux:spacer />
                @if ($testError)
                    <flux:button wire:click="save(true)">{{ __('Save anyway') }}</flux:button>
                @endif
                <flux:button type="submit" variant="primary">{{ __('Test and save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
