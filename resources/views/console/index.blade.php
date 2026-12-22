<x-layouts::console :title="__('Console')">
    <div class="console" x-data="radioConsole({{ Js::from($config) }})" :data-editing="editor !== null">
        <header class="console-header">
            <h1 class="console-title">{{ __('Radio console') }}</h1>

            <p class="console-status" role="status">
                <span class="console-dot" :data-state="connected ? 'locked' : 'searching'"></span>
                <span x-text="connected ? @js(__('Live')) : @js(__('Connecting…'))">{{ __('Connecting…') }}</span>
            </p>

            <div class="console-sound">
                <button type="button" class="console-sound-button" @click="toggleSound()" :aria-pressed="soundOn">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z" /><path x-show="! ! soundOn" d="M15.5 9a4.5 4.5 0 0 1 0 6M18 6.5a8 8 0 0 1 0 11" /><path x-show="! soundOn" d="m16 9.5 5 5m0-5-5 5" /></svg>
                    <span x-text="soundOn ? @js(__('Sound on')) : @js(__('Turn sound on'))">{{ __('Turn sound on') }}</span>
                </button>
                <label class="console-volume" x-show="soundOn" x-cloak>
                    <span class="sr-only">{{ __('Volume') }}</span>
                    <input type="range" min="0" max="1" step="0.01" :value="volume" @input="setVolume($event.target.valueAsNumber)">
                </label>
            </div>

            <nav class="console-nav" aria-label="{{ __('Account') }}">
                <a href="{{ route(auth()->user()->isAdmin() ? 'admin.instances' : 'profile.edit') }}">{{ __('Settings') }}</a>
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
                    <span class="console-secondary" x-show="instances.length > 1" x-text="instance.name"></span>
                    <strong x-text="channelTitle(channel)"></strong>
                    <template x-for="detail in channelDetails(channel)" :key="detail"><span x-text="detail"></span></template>
                    <span class="console-secondary" x-text="channelLabel(channel)" :title="channel.state"></span>
                </div>
            </template>

            {{-- On a phone, one for each sdrtrunk instead --}}
            <template x-for="instance in instances" :key="instance.id">
                <div class="console-chip console-site-chip" :title="instance.name + ' – ' + instanceLabel(instance)">
                    <span class="console-dot" :data-state="instanceState(instance)"></span>
                    <strong x-text="instance.name"></strong>
                </div>
            </template>

            <span class="console-secondary" x-show="connected && channels().length === 0" x-cloak>{{ __('No channels are running.') }}</span>

            <div class="console-layout-bar" x-show="! editor">
                <label x-show="layout.saved.length > 0" x-cloak>
                    <span class="sr-only">{{ __('Layout') }}</span>
                    <select class="console-field" @change="useLayout($event.target.value)">
                        <option value="" :selected="layout.id === null">{{ __('Standard layout') }}</option>
                        <template x-for="saved in layout.saved" :key="saved.id">
                            <option :value="saved.id" :selected="saved.id === layout.id" x-text="saved.name"></option>
                        </template>
                    </select>
                </label>
                <button type="button" class="console-button" @click="startEditing()">{{ __('Edit layout') }}</button>
            </div>
        </section>

        <p class="console-notice" role="alert" x-show="soundError" x-cloak>{{ __('The sound could not be started. This browser may be too old: try a current version of Chrome, Edge, Firefox or Safari.') }}</p>

        <template x-for="instance in connected ? instances.filter((instance) => ! instance.online) : []" :key="instance.id">
            <p class="console-notice" role="status"><strong x-text="instance.name"></strong> {{ __('is not connected, so its calls are missing.') }}</p>
        </template>

        <p class="console-notice" role="alert" x-show="layoutError" x-text="layoutError" x-cloak></p>

        <template x-if="editor">
            @include('console.editor')
        </template>

        <main class="console-main" x-show="! editor">
            <div data-groups>
                {{-- The standard layout fits its groups to the screen --}}
                <template x-if="layout.columns === null">
                    <div class="console-groups">
                        <template x-for="group in board.groups" :key="group.id">
                            <div class="console-groups-item" :style="groupStyle(group)">
                                @include('console.group')
                            </div>
                        </template>
                    </div>
                </template>

                {{-- An operator's own layout has columns --}}
                <template x-if="layout.columns !== null">
                    <div class="console-columns">
                        <template x-for="(width, column) in layout.columns" :key="column">
                            <div class="console-column" :style="`--column-width: ${width}`">
                                <template x-for="group in board.groups.filter((group) => group.column === column)" :key="group.id">
                                    @include('console.group')
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            <p x-show="board.groups.length === 0" x-cloak>
                @can('admin')
                    {{ __('There are no talkgroups yet. Connect an sdrtrunk under Settings.') }}
                @else
                    {{ __('There are no talkgroups yet. An administrator has to connect an sdrtrunk first.') }}
                @endcan
            </p>
        </main>

        <section class="console-log" aria-label="{{ __('Activity log') }}" x-show="! editor" :style="logStyles()">
            <div class="console-log-title">
                <button type="button" class="console-group-toggle console-log-toggle" @click="toggleLog()" :aria-expanded="logOpen">
                    <svg class="console-chevron" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 5 7 9.5 11.5 5" /></svg>
                    {{ __('Activity log') }}
                </button>
                <div class="console-segments" x-show="logOpen" role="group" aria-label="{{ __('Calls to show') }}">
                    <button type="button" @click="showAllCalls(false)" :aria-pressed="! allCalls">{{ __('Console only') }}</button>
                    <button type="button" @click="showAllCalls(true)" :aria-pressed="allCalls">{{ __('All traffic') }}</button>
                </div>
            </div>

            <div class="console-log-scroll" x-show="logOpen" tabindex="0" role="region" aria-label="{{ __('Calls') }}">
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
                                <td x-text="logSite(call)"></td>
                                <td class="console-mono" x-text="logDuration(call)"></td>
                                <td :data-status="logStatus(call)" x-text="logStatus(call)" :title="gaps[call.id] ? @js(__('The sound was interrupted because it arrived too late from the server.')) : ''"></td>
                            </tr>
                        </template>
                        <tr x-show="board.log.length === 0">
                            <td colspan="7" class="console-secondary">{{ __('No calls yet.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="console-log-handle" x-show="logOpen" role="separator" tabindex="0" aria-orientation="horizontal" aria-label="{{ __('Height of the activity log') }}" title="{{ __('Drag to resize, double-click to reset') }}"
                @pointerdown.prevent="resizeLog($event); $el.focus()" @dblclick="setLogHeight(null)" @keydown.down.prevent="nudgeLog(24, $event)" @keydown.up.prevent="nudgeLog(-24, $event)"></div>
        </section>
    </div>
</x-layouts::console>
