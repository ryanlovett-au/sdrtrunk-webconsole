<section class="console-group" :aria-label="group.name" @keydown.escape="volumeOpen = null">
    <div class="console-group-header">
    <button type="button" class="console-group-toggle" @click="toggleGroup(group)" :aria-expanded="! isCollapsed(group)">
        <svg class="console-chevron" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 5 7 9.5 11.5 5" /></svg>
        <span class="console-group-name" x-text="group.name"></span>
        <span class="console-group-active" x-show="board.activeCount(group) > 0" x-text="board.activeCount(group) + ' ' + @js(__('active'))"></span>
    </button>
    <div class="console-pan" role="group" x-show="group.cards.length > 0" :aria-label="@js(__('Speaker for all of')) + ' ' + group.name">
        <button type="button" @click="setGroupPan(group, 'left')" :aria-pressed="groupPan(group) === 'left'" title="{{ __('Whole group on the left speaker') }}" aria-label="{{ __('Left') }}">L</button>
        <button type="button" @click="setGroupPan(group, 'both')" :aria-pressed="groupPan(group) === 'both'" title="{{ __('Whole group on both speakers') }}" aria-label="{{ __('Both') }}">B</button>
        <button type="button" @click="setGroupPan(group, 'right')" :aria-pressed="groupPan(group) === 'right'" title="{{ __('Whole group on the right speaker') }}" aria-label="{{ __('Right') }}">R</button>
    </div>
    <button type="button" class="console-group-mute" x-ref="speaker" @click="volumeOpen = volumeOpen === group.id ? null : group.id" :aria-expanded="volumeOpen === group.id" :data-muted="isGroupMuted(group)" :data-turned-down="! isGroupMuted(group) && groupVolume(group) < 1" :aria-label="@js(__('Volume of')) + ' ' + group.name" :title="isGroupMuted(group) ? @js(__('Group muted')) : @js(__('Group volume')) + ' ' + Math.round(groupVolume(group) * 100) + '%'">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z" /><path x-show="! isGroupMuted(group)" d="M15.5 9a4.5 4.5 0 0 1 0 6M18 6.5a8 8 0 0 1 0 11" /><path x-show="isGroupMuted(group)" d="m16 9.5 5 5m0-5-5 5" /></svg>
        <span class="console-group-level console-mono" x-text="Math.round(groupVolume(group) * 100)"></span>
    </button>
    </div>

    {{-- The group's speaker button opens its mute and volume, which turns all of its cards down --}}
    <div class="console-group-volume" x-show="volumeOpen === group.id" @click.outside="if (volumeOpen === group.id && ! $refs.speaker.contains($event.target)) volumeOpen = null">
        <button type="button" class="console-group-volume-mute" @click="toggleGroupMute(group)" :aria-pressed="isGroupMuted(group)">
            <span x-text="isGroupMuted(group) ? @js(__('Unmute group')) : @js(__('Mute group'))"></span>
        </button>
        <input type="range" class="console-card-volume console-group-slider" min="0" max="1" step="0.05" :value="groupVolume(group)" :style="`--value: ${groupVolume(group) * 100}%`" @input="setGroupVolume(group, $event.target.valueAsNumber)" :aria-label="@js(__('Volume of')) + ' ' + group.name" :disabled="isGroupMuted(group)">
        <span class="console-group-percent console-mono" x-text="Math.round(groupVolume(group) * 100) + '%'"></span>
    </div>

    <div class="console-cards" x-show="! isCollapsed(group) && group.cards.length > 0">
        <template x-for="card in group.cards" :key="card.talkgroup.id">
            <article class="console-card" :data-state="look(card)" :style="cardStyle(card)">
                <div class="console-card-row">
                    <h2 class="console-card-name" x-text="card.talkgroup.name" :title="talkgroupTitle(card.talkgroup)"></h2>
                    <span class="console-card-number console-mono" x-text="card.talkgroup.numbers"></span>
                </div>
                <div class="console-card-row">
                    <span class="console-pill" x-text="label(card)"></span>
                    <span class="console-card-talker" x-text="card.talker"></span>
                    <span class="console-card-site" x-text="card.site"></span>
                </div>
                <p class="console-card-recent console-mono" x-text="card.recent.length > 0 ? @js(__('Recent')) + ': ' + card.recent.join(', ') : ''"></p>
                <div class="console-meter" aria-hidden="true"><span :style="meterStyle(card)"></span></div>
                <div class="console-card-row">
                    <button type="button" class="console-mute" @click="change(card, { muted: ! settingsOf(card).muted })" :aria-pressed="settingsOf(card).muted" :data-by-group="isGroupMuted(group)" :aria-label="@js(__('Mute')) + ' ' + card.talkgroup.name" :title="isGroupMuted(group) ? @js(__('Muted by its group')) : (settingsOf(card).muted ? @js(__('Unmute')) : @js(__('Mute')))">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z" /><path x-show="! isMuted(card, group)" d="M15.5 9a4.5 4.5 0 0 1 0 6M18 6.5a8 8 0 0 1 0 11" /><path x-show="isMuted(card, group)" d="m16 9.5 5 5m0-5-5 5" /></svg>
                    </button>
                    <div class="console-pan" role="group" :aria-label="@js(__('Speaker for')) + ' ' + card.talkgroup.name">
                        <button type="button" @click="setPan(card, 'left')" :aria-pressed="settingsOf(card).pan === 'left'" title="{{ __('Left speaker') }}" aria-label="{{ __('Left') }}">L</button>
                        <button type="button" @click="setPan(card, 'both')" :aria-pressed="settingsOf(card).pan === 'both'" title="{{ __('Both speakers') }}" aria-label="{{ __('Both') }}">B</button>
                        <button type="button" @click="setPan(card, 'right')" :aria-pressed="settingsOf(card).pan === 'right'" title="{{ __('Right speaker') }}" aria-label="{{ __('Right') }}">R</button>
                    </div>
                    <input type="range" class="console-card-volume" min="0" max="1" step="0.05" :value="settingsOf(card).volume" :style="`--value: ${settingsOf(card).volume * 100}%`" @input="change(card, { volume: $event.target.valueAsNumber })" :aria-label="@js(__('Volume of')) + ' ' + card.talkgroup.name">
                    <span class="console-card-percent console-mono" x-text="Math.round(settingsOf(card).volume * 100)"></span>
                </div>
            </article>
        </template>
    </div>

    {{-- A collapsed group lists what is happening in it --}}
    <template x-if="isCollapsed(group) && group.cards.length > 0">
        <ul class="console-summary" x-data="{ get summary() { return board.summary(group) } }">
            <template x-for="card in summary.rows" :key="card.talkgroup.id">
                <li class="console-summary-row" :style="summaryStyle(card)">
                    <span class="console-summary-dot" aria-hidden="true"></span>
                    <span class="console-summary-name" x-text="card.talkgroup.name" :title="talkgroupTitle(card.talkgroup)"></span>
                    <span class="console-summary-talker console-mono" x-text="card.talker"></span>
                    <span class="console-summary-status" x-text="label(card)"></span>
                </li>
            </template>
            <li class="console-summary-more" x-show="summary.more > 0" x-text="'+' + summary.more + ' ' + @js(__('more active'))"></li>
            <li class="console-summary-idle" x-show="summary.rows.length === 0" x-text="(group.cards.length === 1 ? @js(__('1 talkgroup')) : group.cards.length + ' ' + @js(__('talkgroups'))) + ' · ' + @js(__('no activity'))"></li>
        </ul>
    </template>

    <p class="console-group-empty" x-show="group.cards.length === 0">{{ __('No talkgroups here.') }}</p>
</section>
