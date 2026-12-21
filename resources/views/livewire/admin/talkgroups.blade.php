<section class="w-full">
    <div class="mb-6">
        <flux:heading size="xl" level="1">{{ __('Talkgroups') }}</flux:heading>
        <flux:subheading>{{ __('Copied from the aliases in sdrtrunk, which is where to change them.') }}</flux:subheading>
    </div>

    <div class="mb-4 flex flex-wrap gap-4">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by name, group or number')" class="max-w-sm" />

        @if ($this->instances->count() > 1)
            <flux:select wire:model.live="instance" class="max-w-xs" :aria-label="__('sdrtrunk')">
                <flux:select.option value="">{{ __('Every sdrtrunk') }}</flux:select.option>
                @foreach ($this->instances as $option)
                    <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($this->talkgroups->isEmpty())
        <flux:text>{{ $search === '' ? __('No talkgroups yet. They appear once sdrtrunk is connected.') : __('No talkgroups match the search.') }}</flux:text>
    @else
        <flux:table :paginate="$this->talkgroups">
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Number') }}</flux:table.column>
                <flux:table.column>{{ __('Group') }}</flux:table.column>
                <flux:table.column>{{ __('Alias list') }}</flux:table.column>
                <flux:table.column>{{ __('sdrtrunk') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->talkgroups as $talkgroup)
                    <flux:table.row :key="$talkgroup->id">
                        <flux:table.cell variant="strong">
                            <span class="flex items-center gap-2">
                                <span class="size-3 shrink-0 rounded-full border border-zinc-300 dark:border-zinc-600" @if ($talkgroup->color) style="background-color: {{ $talkgroup->color }}" @endif></span>
                                {{ $talkgroup->name }}
                            </span>
                        </flux:table.cell>
                        <flux:table.cell>{{ $talkgroup->numbers }}</flux:table.cell>
                        <flux:table.cell>{{ $talkgroup->alias_group ?? '–' }}</flux:table.cell>
                        <flux:table.cell>{{ $talkgroup->alias_list }}</flux:table.cell>
                        <flux:table.cell>{{ $talkgroup->instance?->name }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>
