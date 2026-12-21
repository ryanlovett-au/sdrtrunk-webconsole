import { Board, type Card, type Group, talker } from './board';
import { type CardState, ink, paint } from './colors';
import { Connection } from './connection';
import type { Call, Channel, ConsoleConfig, Instance, Layout, RelayMessage } from './types';

const STATE_LABELS: Record<CardState, string> = {
    idle: 'IDLE',
    active: 'RX',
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
                config.relayUrl ?? `${location.protocol.replace('http', 'ws')}//${location.host}/console`,
                config.ticketUrl,
                document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                {
                    message: (message) => this.receive(message),
                    status: (connected) => this.connectionChanged(connected),
                    signedOut: () => location.reload(),
                },
            );
            void connection.start();
        },

        destroy() {
            connection.stop();
            clearInterval(clock);
            clearTimeout(reloadTimer);
            theme.disconnect();
            resize.disconnect();
        },

        receive(message: RelayMessage) {
            switch (message.type) {
                case 'ready':
                    this.instances = message.instances;
                    this.subscribe();
                    break;
                case 'calls':
                    this.board.setCalls(message.calls);
                    break;
                case 'call':
                    this.board.updateCall(message.call);
                    break;
                case 'call_removed':
                    this.board.removeCall(message.id);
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
            }
        },

        subscribe() {
            connection.send({
                type: 'subscribe',
                calls: this.allCalls ? 'all' : 'cards',
                talkgroups: this.board.talkgroupIds().map((id) => ({ id, audio: false })),
            });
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
            const colors = paint(card.talkgroup.color, card.talkgroup.id, card.state, this.dark);

            return `--card-fill: ${colors.fill}; --card-border: ${colors.border}; --card-text: ${colors.text}; --card-sub: ${colors.secondary}`;
        },

        stateLabel: (card: Card): string => STATE_LABELS[card.state],

        channels(): { instance: Instance; channel: Channel }[] {
            return this.instances.flatMap((instance) => instance.channels.map((channel) => ({ instance, channel })));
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

/** Conveniences for this browser only. Storage can be unavailable, for example in a private window. */
function remembered<T>(key: string, fallback: T): T {
    try {
        return JSON.parse(localStorage.getItem(key) ?? 'null') ?? fallback;
    } catch {
        return fallback;
    }
}

function remember(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // It is only forgotten on the next visit
    }
}
