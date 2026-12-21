import { AudioEngine } from './audio';
import { Board, type Card, type Group, isLive, talker } from './board';
import { ink, type Look, paint } from './colors';
import { Connection, relayAddress } from './connection';
import type { MixerLevels } from './mixer.worklet';
import { type CardSettings, DEFAULT_SETTINGS, gainsOf, meterOf, type Pan, remember, remembered, SILENT } from './settings';
import type { Call, Channel, ConsoleConfig, Instance, Layout, RelayMessage } from './types';

const LABELS: Record<Look, string> = {
    idle: 'IDLE',
    active: 'RX',
    muted: 'RX MUTED',
    encrypted: 'ENCRYPTED',
    hang: 'HANG',
    'hang-encrypted': 'HANG',
};

/** Groups with more cards than this are given another column, as far as there is room */
const CARDS_PER_COLUMN = 10;

const COLUMN_WIDTH = 312;

/**
 * The console page. Used from the Blade view as x-data="radioConsole(config)".
 */
export function radioConsole(config: ConsoleConfig) {
    let connection: Connection;
    let audio: AudioEngine;
    let startOnGesture: (() => void) | undefined;
    let clock: ReturnType<typeof setInterval>;
    let theme: MutationObserver;
    let resize: ResizeObserver;
    let reloadTimer: ReturnType<typeof setTimeout> | undefined;

    return {
        board: new Board(),
        instances: [] as Instance[],
        connected: false,
        time: '',
        dark: false,
        columns: 1,
        allCalls: remembered('console.all-calls', false),
        collapsed: remembered<string[]>('console.collapsed', []),
        /** What the operator wants, as opposed to what the browser allows */
        soundWanted: remembered('console.sound', false),
        soundOn: false,
        soundError: false,
        volume: remembered('console.volume', 1),
        settings: remembered<Record<string, CardSettings>>('console.cards', {}),
        mutedGroups: remembered<string[]>('console.muted-groups', []),
        $root: undefined as unknown as HTMLElement,

        init() {
            this.board.setLayout(config.layout);

            this.dark = document.documentElement.classList.contains('dark');
            theme = new MutationObserver(() => (this.dark = document.documentElement.classList.contains('dark')));
            theme.observe(document.documentElement, { attributeFilter: ['class'] });

            resize = new ResizeObserver(([entry]) => (this.columns = Math.max(1, Math.floor(entry.contentRect.width / COLUMN_WIDTH))));
            resize.observe(this.$root.querySelector('[data-groups]') as HTMLElement);

            const tick = () => (this.time = new Date().toLocaleTimeString([], { hour12: false }));
            tick();
            clock = setInterval(tick, 1000);

            connection = new Connection(
                relayAddress(config.relayUrl, location),
                config.ticketUrl,
                document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                {
                    message: (message) => this.receive(message),
                    audio: (message) => audio.receive(message),
                    status: (connected) => this.connectionChanged(connected),
                    signedOut: () => location.reload(),
                },
            );
            void connection.start();

            audio = new AudioEngine(
                (levels) => this.showLevels(levels),
                (running) => this.soundChanged(running),
            );

            if (this.soundWanted) {
                // Browsers keep the sound off after loading a page, until something on it was clicked or typed
                startOnGesture = () => {
                    // Letting go of a key that was pressed before the page loaded, as when reloading, doesn't count
                    if (this.soundWanted && !this.soundOn && navigator.userActivation?.hasBeenActive !== false) {
                        void this.startSound();
                    }
                };
                document.addEventListener('pointerup', startOnGesture);
                document.addEventListener('keyup', startOnGesture);
            }
        },

        destroy() {
            connection.stop();
            audio.stop();
            clearInterval(clock);
            clearTimeout(reloadTimer);
            theme.disconnect();
            resize.disconnect();

            if (startOnGesture) {
                document.removeEventListener('pointerup', startOnGesture);
                document.removeEventListener('keyup', startOnGesture);
            }
        },

        receive(message: RelayMessage) {
            switch (message.type) {
                case 'ready':
                    this.instances = message.instances;
                    this.subscribe();
                    break;
                case 'calls':
                    this.board.setCalls(message.calls);
                    this.updateGains();
                    break;
                case 'call':
                    this.board.updateCall(message.call);
                    this.updateSound(message.call);
                    break;
                case 'call_removed':
                    this.board.removeCall(message.id);
                    audio.end(message.id);
                    break;
                case 'instance':
                    this.instances = [...this.instances.filter(({ id }) => id !== message.instance.id), message.instance].sort((a, b) =>
                        a.name.localeCompare(b.name),
                    );
                    break;
                case 'instance_removed':
                    this.instances = this.instances.filter(({ id }) => id !== message.instance_id);
                    this.reloadLayout();
                    break;
                case 'directory_changed':
                    this.reloadLayout();
                    break;
            }
        },

        connectionChanged(connected: boolean) {
            this.connected = connected;

            if (!connected) {
                // How the calls in progress end won't be heard
                this.board.setCalls([...this.board.log].reverse().map((call) => ({ ...call, active: false })));
                audio.endAll();
            }
        },

        subscribe() {
            connection.send({
                type: 'subscribe',
                calls: this.allCalls ? 'all' : 'cards',
                talkgroups: this.board.groups.flatMap((group) =>
                    group.cards.map((card) => ({ id: card.talkgroup.id, audio: this.soundOn && !this.isMuted(card, group) })),
                ),
            });
        },

        async startSound() {
            this.soundError = false;

            try {
                await audio.start(this.volume);
            } catch (error) {
                console.error(error);
                audio.stop();
                this.soundError = true;
            }
        },

        toggleSound() {
            this.soundWanted = !this.soundOn;
            remember('console.sound', this.soundWanted);

            if (this.soundWanted) {
                void this.startSound();
            } else {
                audio.stop();
            }
        },

        soundChanged(on: boolean) {
            if (on !== this.soundOn) {
                this.soundOn = on;
                this.updateGains();
                this.subscribe();
            }
        },

        setVolume(volume: number) {
            this.volume = volume;
            audio.setVolume(volume);
            remember('console.volume', volume);
        },

        settingsOf(card: Card): CardSettings {
            return this.settings[card.talkgroup.id] ?? DEFAULT_SETTINGS;
        },

        change(card: Card, change: Partial<CardSettings>) {
            this.settings[card.talkgroup.id] = { ...this.settingsOf(card), ...change };
            remember('console.cards', this.settings);
            this.updateGains();

            if (change.muted !== undefined) {
                this.subscribe();
            }
        },

        setPan(card: Card, pan: Pan) {
            this.change(card, { pan });
        },

        isGroupMuted(group: Group): boolean {
            return this.mutedGroups.includes(group.id);
        },

        toggleGroupMute(group: Group) {
            this.mutedGroups = this.isGroupMuted(group) ? this.mutedGroups.filter((id) => id !== group.id) : [...this.mutedGroups, group.id];
            remember('console.muted-groups', this.mutedGroups);
            this.updateGains();
            this.subscribe();
        },

        /** By itself or by its group. */
        isMuted(card: Card, group?: Group): boolean {
            const inGroup = group ?? this.board.groupOf(card);

            return this.settingsOf(card).muted || (inGroup !== undefined && this.isGroupMuted(inGroup));
        },

        /** Applies the settings of its card to a call, or lets it finish. */
        updateSound(call: Call) {
            if (!call.active) {
                audio.end(call.id);

                return;
            }

            // A call to patched talkgroups plays once, as the first card that isn't muted says
            const card = this.board.cardsOf(call).find((candidate) => !this.isMuted(candidate));
            audio.setGains(call.id, card ? gainsOf(this.settingsOf(card)) : SILENT);
        },

        updateGains() {
            this.board.log.filter((call) => call.active).forEach((call) => this.updateSound(call));
        },

        showLevels(levels: MixerLevels) {
            for (const [id, peak] of levels) {
                const call = this.board.call(id);

                for (const card of call?.active ? this.board.cardsOf(call) : []) {
                    card.level = meterOf(peak);
                }
            }
        },

        /** Several changes often arrive together. */
        reloadLayout() {
            clearTimeout(reloadTimer);
            reloadTimer = setTimeout(async () => {
                const response = await fetch(config.layoutUrl, { headers: { Accept: 'application/json' } }).catch(() => null);

                if (response?.ok) {
                    this.board.setLayout((await response.json()) as Layout);
                    this.subscribe();
                }
            }, 500);
        },

        showAllCalls(all: boolean) {
            this.allCalls = all;
            remember('console.all-calls', all);
            this.subscribe();
        },

        isCollapsed(group: Group): boolean {
            return this.collapsed.includes(group.id);
        },

        toggleGroup(group: Group) {
            this.collapsed = this.isCollapsed(group) ? this.collapsed.filter((id) => id !== group.id) : [...this.collapsed, group.id];
            remember('console.collapsed', this.collapsed);
        },

        /** A collapsed group only shows the cards that something is happening on. */
        visibleCards(group: Group): Card[] {
            return this.isCollapsed(group) ? group.cards.filter((card) => card.state !== 'idle') : group.cards;
        },

        groupStyle(group: Group): string {
            const span = this.isCollapsed(group) ? 1 : Math.ceil(group.cards.length / CARDS_PER_COLUMN);

            return `grid-column: span ${Math.min(span, this.columns)}`;
        },

        cardStyle(card: Card): string {
            const colors = paint(card.talkgroup.color, card.talkgroup.id, this.look(card), this.dark);

            return `--card-fill: ${colors.fill}; --card-border: ${colors.border}; --card-text: ${colors.text}; --card-sub: ${colors.secondary}`;
        },

        look(card: Card): Look {
            return card.state === 'active' && this.isMuted(card) ? 'muted' : card.state;
        },

        label(card: Card): string {
            return LABELS[this.look(card)];
        },

        meterStyle: (card: Card): string => `transform: scaleX(${isLive(card) ? card.level.toFixed(3) : 0})`,

        channels(): { instance: Instance; channel: Channel }[] {
            return this.instances.flatMap((instance) =>
                [...instance.channels].sort((a, b) => (a.name ?? '').localeCompare(b.name ?? '')).map((channel) => ({ instance, channel })),
            );
        },

        channelTitle: (channel: Channel): string => channel.name || channel.site || channel.system || 'Channel',

        channelState(channel: Channel): 'locked' | 'searching' | 'stopped' {
            if (['CONTROL', 'ACTIVE', 'CALL', 'DATA', 'ENCRYPTED'].includes(channel.state ?? '')) {
                return 'locked';
            }

            // Silence is normal on a conventional channel, but a control channel always transmits
            return ['NBFM', 'AM'].includes(channel.decoder ?? '') ? 'stopped' : 'searching';
        },

        megahertz: (hertz: number | null): string => (hertz ? (hertz / 1e6).toFixed(5) : ''),

        logStyle(call: Call): string {
            const card = this.board.cardOf(call);

            return card ? `color: ${ink(card.talkgroup.color, card.talkgroup.id, this.dark)}` : '';
        },

        logTime: (call: Call): string => new Date(call.started_at).toLocaleTimeString([], { hour12: false }),

        logStatus(call: Call): string {
            if (call.encrypted) {
                return 'ENCRYPTED';
            }

            return call.active ? 'RX' : '';
        },

        logDuration: (call: Call): string => (call.active ? '' : `${Math.max(1, Math.round(call.duration_ms / 1000))} s`),

        talker,
    };
}
