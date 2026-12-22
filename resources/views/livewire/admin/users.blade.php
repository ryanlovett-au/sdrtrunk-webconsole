<section class="w-full">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Users') }}</flux:heading>
            <flux:subheading>{{ __('Invite operators and administrators, change roles and disable access.') }}</flux:subheading>
        </div>

        <flux:modal.trigger name="invite-user">
            <flux:button variant="primary" icon="user-plus" data-test="invite-user-button">{{ __('Invite user') }}</flux:button>
        </flux:modal.trigger>
    </div>

    <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by name or email')" class="mb-4 max-w-sm" />

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Email') }}</flux:table.column>
            <flux:table.column>{{ __('Role') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @foreach ($this->users as $user)
                <flux:table.row :key="$user->id">
                    <flux:table.cell variant="strong">{{ $user->name }}</flux:table.cell>
                    <flux:table.cell>{{ $user->email }}</flux:table.cell>
                    <flux:table.cell>{{ $user->role->label() }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($user->isDisabled())
                            <flux:badge size="sm" color="red" inset="top bottom">{{ __('Disabled') }}</flux:badge>
                        @elseif ($user->isPending())
                            <flux:badge size="sm" color="amber" inset="top bottom">{{ __('Invited') }}</flux:badge>
                        @else
                            <flux:badge size="sm" color="green" inset="top bottom">{{ __('Active') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @unless ($user->is(auth()->user()))
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :name', ['name' => $user->name])" />

                                <flux:menu>
                                    @if ($user->isPending())
                                        <flux:menu.item icon="envelope" wire:click="resendInvitation({{ $user->id }})">{{ __('Resend invitation') }}</flux:menu.item>
                                    @endif

                                    @if ($user->isAdmin())
                                        <flux:menu.item icon="user" wire:click="setRole({{ $user->id }}, 'operator')">{{ __('Make operator') }}</flux:menu.item>
                                    @else
                                        <flux:menu.item icon="shield-check" wire:click="setRole({{ $user->id }}, 'admin')">{{ __('Make admin') }}</flux:menu.item>
                                    @endif

                                    <flux:menu.separator />

                                    @if ($user->isDisabled())
                                        <flux:menu.item icon="lock-open" wire:click="enable({{ $user->id }})">{{ __('Enable') }}</flux:menu.item>
                                    @else
                                        <flux:menu.item icon="no-symbol" variant="danger" wire:click="disable({{ $user->id }})" wire:confirm="{{ __('Disable :name? They will be signed out and cannot sign in until enabled.', ['name' => $user->name]) }}">{{ __('Disable') }}</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        @endunless
                    </flux:table.cell>
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>

    <flux:modal name="invite-user" class="md:w-96" :dismissible="false" :escapable="false">
        <form wire:submit="invite" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Invite user') }}</flux:heading>
                <flux:text class="mt-2">{{ __('They will receive an email with a link to set their password.') }}</flux:text>
            </div>

            <flux:input wire:model="name" :label="__('Name')" required />
            <flux:input wire:model="email" :label="__('Email')" type="email" required />

            <flux:select wire:model="role" :label="__('Role')">
                @foreach (\App\Enums\Role::cases() as $role)
                    <flux:select.option :value="$role->value">{{ $role->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex">
                <flux:spacer />
                <flux:button type="submit" variant="primary">{{ __('Send invitation') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
