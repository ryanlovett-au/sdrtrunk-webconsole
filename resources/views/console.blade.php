<x-layouts::console :title="__('Console')">
    <div class="console" x-data="radioConsole({{ Js::from($config) }})">
        <header class="console-header">
            <h1 class="console-title">{{ __('Radio console') }}</h1>

            <p class="console-status" role="status">
                <span class="console-dot" :data-state="connected ? 'locked' : 'searching'"></span>
                <span x-text="connected ? @js(__('Live')) : @js(__('Connecting…'))">{{ __('Connecting…') }}</span>
            </p>

            <nav class="console-nav" aria-label="{{ __('Account') }}">
                @can('admin')
                    <a href="{{ route('admin.instances') }}">{{ __('Administration') }}</a>
                @endcan
                <a href="{{ route('profile.edit') }}">{{ __('Settings') }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit">{{ __('Log out') }}</button>
                </form>
            </nav>

            <time class="console-clock console-mono" x-text="time"></time>
        </header>

        <section class="console-strip" aria-label="{{ __('Channels') }}">
            <span class="console-strip-title">{{ __('Channels') }}</span>

            <template x-for="{ instance, channel } in channels()" :key="instance.id + channel.key">
                <div class="console-chip" :title="instance.name + ' – ' + (channel.name ?? '')">
                    <span class="console-dot" :data-state="channelState(channel)"></span>
                    <strong x-text="channelTitle(channel)"></strong>
                    <span x-show="channel.site && channel.site !== channelTitle(channel)" x-text="channel.site"></span>
                    <span class="console-mono" x-text="megahertz(channel.frequency)"></span>
                    <span class="console-secondary" x-text="channel.state ?? ''"></span>
                </div>
            </template>

            <span class="console-secondary" x-show="connected && channels().length === 0" x-cloak>{{ __('No channels are running.') }}</span>
        </section>

        <template x-for="instance in connected ? instances.filter((instance) => ! instance.online) : []" :key="instance.id">
            <p class="console-notice" role="status"><strong x-text="instance.name"></strong> {{ __('is not connected, so its calls are missing.') }}</p>
        </template>

        <main class="console-main">
            <div class="console-groups" data-groups>
                <template x-for="group in board.groups" :key="group.id">
                    <section class="console-group" :style="groupStyle(group)" :aria-label="group.name">
                        <button type="button" class="console-group-header" @click="toggleGroup(group)" :aria-expanded="! isCollapsed(group)">
                            <svg class="console-chevron" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 5 7 9.5 11.5 5" /></svg>
                            <span class="console-group-name" x-text="group.name"></span>
                            <span class="console-group-active" x-show="board.activeCount(group) > 0" x-text="board.activeCount(group) + ' ' + @js(__('active'))"></span>
                        </button>

                        <div class="console-cards" x-show="visibleCards(group).length > 0">
                            <template x-for="card in visibleCards(group)" :key="card.talkgroup.id">
                                <article class="console-card" :data-state="card.state" :style="cardStyle(card)">
                                    <div class="console-card-row">
                                        <h2 class="console-card-name" x-text="card.talkgroup.name" :title="card.talkgroup.name"></h2>
                                        <span class="console-card-number console-mono" x-text="card.talkgroup.numbers"></span>
                                    </div>
                                    <div class="console-card-row">
                                        <span class="console-pill" x-text="stateLabel(card)"></span>
                                        <span class="console-card-talker" x-text="card.talker"></span>
                                        <span class="console-card-site" x-text="card.site"></span>
                                    </div>
                                    <p class="console-card-recent console-mono" x-text="card.recent.length > 0 ? @js(__('Recent')) + ': ' + card.recent.join(', ') : ''"></p>
                                </article>
                            </template>
                        </div>

                        <p class="console-group-empty" x-show="visibleCards(group).length === 0" x-text="group.cards.length + ' ' + @js(__('talkgroups, none active'))"></p>
                    </section>
                </template>
            </div>

            <p x-show="board.groups.length === 0" x-cloak>
                @can('admin')
                    {{ __('There are no talkgroups yet. Connect an sdrtrunk under Administration.') }}
                @else
                    {{ __('There are no talkgroups yet. An administrator has to connect an sdrtrunk first.') }}
                @endcan
            </p>
        </main>

        <section class="console-log" aria-label="{{ __('Activity log') }}">
            <div class="console-log-title">
                <h2>{{ __('Activity log') }}</h2>
                <div class="console-segments" role="group" aria-label="{{ __('Calls to show') }}">
                    <button type="button" @click="showAllCalls(false)" :aria-pressed="! allCalls">{{ __('Console only') }}</button>
                    <button type="button" @click="showAllCalls(true)" :aria-pressed="allCalls">{{ __('All traffic') }}</button>
                </div>
            </div>

            <div class="console-log-scroll" tabindex="0" role="region" aria-label="{{ __('Calls') }}">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Time') }}</th>
                            <th scope="col">{{ __('Talkgroup') }}</th>
                            <th scope="col">{{ __('Number') }}</th>
                            <th scope="col">{{ __('Radio') }}</th>
                            <th scope="col">{{ __('Site') }}</th>
                            <th scope="col">{{ __('Length') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="call in board.log" :key="call.id">
                            <tr :data-off-console="! board.isOnBoard(call)">
                                <td class="console-mono" x-text="logTime(call)"></td>
                                <td class="console-log-talkgroup" :style="logStyle(call)" x-text="board.label(call)"></td>
                                <td class="console-mono" x-text="call.to.value ?? ''"></td>
                                <td x-text="talker(call)"></td>
                                <td x-text="call.site ?? ''"></td>
                                <td class="console-mono" x-text="logDuration(call)"></td>
                                <td :data-status="logStatus(call)" x-text="logStatus(call)"></td>
                            </tr>
                        </template>
                        <tr x-show="board.log.length === 0">
                            <td colspan="7" class="console-secondary">{{ __('No calls yet.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-layouts::console>
