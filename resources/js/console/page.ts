import { AudioEngine } from './audio';
import { Board, type Card, type Group, isLive, talker } from './board';
import { CHANNEL_LABELS, channelDetails, channelState, channelTitle, instanceState } from './channels';
import { CLEAR_ALERT, CLEAR_ALERT_FILL, hex, ink, type Look, paint } from './colors';
import { Connection, relayAddress } from './connection';
import { type DraftColumn, LayoutEditor } from './editor';
import type { MixerLevels } from './mixer.worklet';
import { type CardSettings, DEFAULT_SETTINGS, gainsOf, isDefault, meterOf, type Pan, remember, remembered, scaled, SILENT } from './settings';
import type { Call, Channel, ConsoleConfig, ConsoleSettings, Instance, Layout, RelayMessage, SettingsChanges, Talkgroup } from './types';

const LABELS: Record<Look, string> = {
    idle: 'IDLE',
    active: 'RX',
    muted: 'RX MUTED',
    encrypted: 'ENCRYPTED',
    clear: 'CLEAR',
    hang: 'HANG',
    'hang-encrypted': 'HANG',
    'hang-clear': 'HANG',
};

/** Calls whose clear audio alert was played, or that were going on already, so that it plays once per call */
const alerted = new Set<number>();
const ALERTED_KEPT = 500;

/** Groups with more cards than this are given another column, as far as there is room */
const CARDS_PER_COLUMN = 10;

const COLUMN_WIDTH = 312;

/** Settings are saved once they haven't changed for this long */
const SETTINGS_DELAY_MS = 1000;

const LOG_MIN_HEIGHT = 110;

/** What the log always leaves for the rest of the page */
const LOG_MARGIN = 260;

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
    let settingsTimer: ReturnType<typeof setTimeout> | undefined;
    let dragging: { refresh: () => void; stop: () => void } | undefined;
    let fitEditor: ResizeObserver | undefined;
    /** Changes that weren't sent yet */
    let unsent: SettingsChanges = {};
    let sendSettings: () => void;
    let returned: () => void;
    let warnUnsaved: (event: BeforeUnloadEvent) => void;

    const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    const request = (url: string, method = 'GET', body?: unknown, keepalive = false): Promise<Response | null> =>
        fetch(url, {
            method,
            keepalive,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: body === undefined ? undefined : JSON.stringify(body),
        }).catch(() => null);

    // Before they were kept in the account they were kept in the browser
    const kept: Partial<ConsoleSettings> = config.layout.settings ?? {
        cards: remembered('console.cards', {}),
        mutedGroups: remembered('console.muted-groups', []),
        collapsed: remembered('console.collapsed', []),
    };

    return {
        board: new Board(),
        instances: [] as Instance[],
        connected: false,
        time: '',
        dark: false,
        columns: 1,
        allCalls: remembered('console.all-calls', false),
        layout: config.layout,
        /** How many times the sound of a call was interrupted here, by call id */
        gaps: {} as Record<number, number>,
        layoutError: '',
        editor: null as LayoutEditor | null,
        saving: false,
        logOpen: remembered('console.log-open', true),
        /** In pixels, or null for the standard height */
        logHeight: remembered<number | null>('console.log-height', null),
        collapsed: kept.collapsed ?? [],
        /** What the operator wants, as opposed to what the browser allows */
        soundWanted: remembered('console.sound', false),
        soundOn: false,
        soundError: false,
        volume: remembered('console.volume', 1),
        settings: { ...kept.cards } as Record<string, CardSettings>,
        mutedGroups: kept.mutedGroups ?? [],
        groupVolumes: { ...kept.groupVolumes } as Record<string, number>,
        /** The group whose volume is open. Kept here, because its group is drawn again when the layout reloads. */
        volumeOpen: null as string | null,
        $root: undefined as unknown as HTMLElement,
        $nextTick: undefined as unknown as (callback: () => void) => void,

        init() {
            this.board.setLayout(config.layout);

            sendSettings = () => this.sendSettings(true);
            addEventListener('pagehide', sendSettings);

            if (config.layout.settings === null && Object.keys(this.settings).length + this.mutedGroups.length + this.collapsed.length > 0) {
                this.saveSettings({ cards: this.settings, mutedGroups: this.mutedGroups, collapsed: this.collapsed });
            }

            // The operator may have changed something in another browser
            returned = () => {
                if (document.visibilityState === 'visible' && this.editor === null) {
                    this.reloadLayout();
                }

                // A phone can have stopped the sound while it was locked
                if (document.visibilityState === 'visible' && this.soundWanted) {
                    audio.resume();
                }
            };
            document.addEventListener('visibilitychange', returned);
            warnUnsaved = (event) => this.editor?.isChanged() && event.preventDefault();
            addEventListener('beforeunload', warnUnsaved);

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
                csrfToken,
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
            this.sendSettings(true);
            dragging?.stop();
            fitEditor?.disconnect();
            removeEventListener('pagehide', sendSettings);
            document.removeEventListener('visibilitychange', returned);
            removeEventListener('beforeunload', warnUnsaved);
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
                    message.calls.forEach((call) => this.alerted(call));
                    this.board.setCalls(message.calls);
                    this.updateGains();
                    break;
                case 'call':
                    this.board.updateCall(message.call);
                    this.updateSound(message.call);
                    this.alertClearAudio(message.call);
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
            // The relay takes nothing but the ticket until it says that it is ready, and this is called again then
            if (!this.connected) {
                return;
            }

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
            const settings = { ...this.settingsOf(card), ...change };
            this.settings[card.talkgroup.id] = settings;
            this.saveSettings({ cards: { [card.talkgroup.id]: isDefault(settings) ? null : settings } });
            this.updateGains();

            if (change.muted !== undefined) {
                this.subscribe();
            }
        },

        setPan(card: Card, pan: Pan) {
            this.change(card, { pan });
        },

        /** The speaker all of its cards use, or null when they differ. */
        groupPan(group: Group): Pan | null {
            const pans = new Set(group.cards.map((card) => this.settingsOf(card).pan));

            return pans.size === 1 ? [...pans][0] : null;
        },

        setGroupPan(group: Group, pan: Pan) {
            const cards: Record<string, CardSettings | null> = {};

            for (const card of group.cards) {
                const settings = { ...this.settingsOf(card), pan };
                this.settings[card.talkgroup.id] = settings;
                cards[card.talkgroup.id] = isDefault(settings) ? null : settings;
            }

            this.saveSettings({ cards });
            this.updateGains();
        },

        isGroupMuted(group: Group): boolean {
            return this.mutedGroups.includes(group.id);
        },

        toggleGroupMute(group: Group) {
            this.mutedGroups = this.isGroupMuted(group) ? this.mutedGroups.filter((id) => id !== group.id) : [...this.mutedGroups, group.id];
            this.saveSettings({ mutedGroups: this.mutedGroups });
            this.updateGains();
            this.subscribe();
        },

        /** From 0 to 1; the volume of each of its cards is turned down by it. */
        groupVolume(group: Group): number {
            return this.groupVolumes[group.id] ?? 1;
        },

        setGroupVolume(group: Group, volume: number) {
            const volumes = { ...this.groupVolumes, [group.id]: volume };

            if (volume >= 1) {
                delete volumes[group.id];
            }

            this.groupVolumes = volumes;
            this.saveSettings({ groupVolumes: this.groupVolumes });
            this.updateGains();
        },

        /** By itself or by its group. */
        isMuted(card: Card, group?: Group): boolean {
            const inGroup = group ?? this.board.groupOf(card);

            return this.settingsOf(card).muted || (inGroup !== undefined && this.isGroupMuted(inGroup));
        },

        /** Whether the clear audio alert of a call was played already, and from now on it was. */
        alerted(call: Call): boolean {
            if (alerted.has(call.id)) {
                return true;
            }

            alerted.add(call.id);

            if (alerted.size > ALERTED_KEPT) {
                alerted.delete(alerted.values().next().value as number);
            }

            return false;
        },

        /** Even when its card is muted, as in sdrtrunk's desktop console. */
        alertClearAudio(call: Call) {
            const card = this.board.cardsOf(call)[0];

            if (call.clear_alert && call.active && card && !this.alerted(call) && this.soundOn) {
                const { pan } = this.settingsOf(card);
                audio.alert(pan !== 'right', pan !== 'left');
            }
        },

        /** Applies the settings of its card to a call, or lets it finish. */
        updateSound(call: Call) {
            if (!call.active) {
                audio.end(call.id);

                return;
            }

            // A call to patched talkgroups plays once, as the first card that isn't muted says
            const card = this.board.cardsOf(call).find((candidate) => !this.isMuted(candidate));
            const group = card && this.board.groupOf(card);
            audio.setGains(call.id, card ? scaled(gainsOf(this.settingsOf(card)), group ? this.groupVolume(group) : 1) : SILENT);
        },

        updateGains() {
            this.board.log.filter((call) => call.active).forEach((call) => this.updateSound(call));
        },

        showLevels(levels: MixerLevels) {
            for (const [id, peak, gaps] of levels) {
                const call = this.board.call(id);

                if (gaps > 0 && this.gaps[id] !== gaps) {
                    this.gaps = { ...this.gaps, [id]: gaps };
                }

                for (const card of call?.active ? this.board.cardsOf(call) : []) {
                    card.level = meterOf(peak);
                }
            }
        },

        /** Several changes often arrive together. */
        reloadLayout() {
            clearTimeout(reloadTimer);
            reloadTimer = setTimeout(async () => {
                await this.showLayout(await request(config.layoutUrl));
            }, 500);
        },

        /** @returns whether the app sent a layout */
        async showLayout(response: Response | null): Promise<boolean> {
            if (!response?.ok) {
                return false;
            }

            this.layout = (await response.json()) as Layout;
            this.board.setLayout(this.layout);

            // What was changed here in the meantime wins
            if (this.layout.settings && settingsTimer === undefined) {
                this.settings = { ...this.layout.settings.cards };
                this.mutedGroups = this.layout.settings.mutedGroups ?? [];
                this.groupVolumes = { ...this.layout.settings.groupVolumes };
                this.collapsed = this.layout.settings.collapsed ?? [];
            }

            this.updateGains();
            this.subscribe();

            return true;
        },

        /** @param id of one of the operator's own layouts, or empty for the standard one */
        async useLayout(id: string) {
            this.layoutError = '';
            this.saveSettings({ layout: id || null });
            await this.sendSettings();

            if (!(await this.showLayout(await request(config.layoutUrl)))) {
                this.layoutError = 'The layout could not be loaded. Try again.';
            }
        },

        saveSettings(changes: SettingsChanges) {
            unsent = { ...unsent, ...changes, cards: { ...unsent.cards, ...changes.cards } };
            clearTimeout(settingsTimer);
            settingsTimer = setTimeout(() => this.sendSettings(), SETTINGS_DELAY_MS);
        },

        /** @param leaving when the page is closing, which only matters if something wasn't saved yet */
        async sendSettings(leaving = false) {
            if (leaving && settingsTimer === undefined) {
                return;
            }

            clearTimeout(settingsTimer);
            settingsTimer = undefined;

            const changes = unsent;
            unsent = {};
            const response = await request(config.settingsUrl, 'PATCH', changes, leaving);

            if (!response?.ok && !leaving) {
                // Goes along with the next change, unless that is about the same setting
                unsent = { ...changes, ...unsent, cards: { ...changes.cards, ...unsent.cards } };
            }
        },

        async startEditing() {
            this.layoutError = '';
            const response = await request(config.talkgroupsUrl);

            if (!response?.ok) {
                this.layoutError = 'The talkgroups could not be loaded. Try again.';

                return;
            }

            const talkgroups = (await response.json()) as Talkgroup[];
            // Only loaded when it is needed
            const { enableDragging } = await import('./dragging');

            this.editor = new LayoutEditor(this.layout, talkgroups, 'My layout', this.columns);
            this.$nextTick(() => {
                const root = this.$root.querySelector('[data-editor]') as HTMLElement;
                const columns = root.querySelector('[data-editor-columns]') as HTMLElement;

                dragging = enableDragging(root, () => this.editor);
                // The columns wrap as on the console, which has the whole width: --scale is the share they get
                fitEditor = new ResizeObserver(() => {
                    const padding = Number.parseFloat(getComputedStyle(columns).paddingLeft) * 2;
                    const scale = Math.min(1, (columns.clientWidth - padding) / (root.clientWidth - padding));

                    root.style.setProperty('--scale', scale.toFixed(4));
                });
                fitEditor.observe(columns);
            });
        },

        addColumn() {
            this.editor?.addColumn();
            this.$nextTick(() => dragging?.refresh());
        },

        addGroup(column: DraftColumn) {
            const group = this.editor?.addGroup(column);
            this.$nextTick(() => {
                dragging?.refresh();
                this.$root.querySelector<HTMLInputElement>(`[data-group="${group?.id}"] input`)?.focus();
            });
        },

        nudgeGroup(id: string, key: string) {
            this.editor?.nudgeGroup(id, key);
            // Moving the group takes the focus away from it
            this.$nextTick(() => {
                dragging?.refresh();
                this.$root.querySelector<HTMLElement>(`[data-group="${id}"] [data-drag-handle]:is(button)`)?.focus();
            });
        },

        stopEditing() {
            dragging?.stop();
            dragging = undefined;
            fitEditor?.disconnect();
            fitEditor = undefined;
            this.editor = null;
        },

        cancelEditing(question: string) {
            if (!this.editor?.isChanged() || confirm(question)) {
                this.layoutError = '';
                this.stopEditing();
            }
        },

        async saveLayout(asNew = false) {
            const editor = this.editor;

            if (editor === null || this.saving) {
                return;
            }

            this.saving = true;
            const response =
                editor.id === null || asNew
                    ? await request(config.layoutsUrl, 'POST', editor.document())
                    : await request(`${config.layoutsUrl}/${editor.id}`, 'PUT', editor.document());
            await this.finishEditing(response);
        },

        async deleteLayout(question: string) {
            if (this.editor?.id && !this.saving && confirm(question)) {
                this.saving = true;
                await this.finishEditing(await request(`${config.layoutsUrl}/${this.editor.id}`, 'DELETE'));
            }
        },

        async finishEditing(response: Response | null) {
            if (await this.showLayout(response)) {
                this.layoutError = '';
                this.stopEditing();
            } else {
                const problem = (await response?.json().catch(() => null)) as { message?: string } | null | undefined;
                this.layoutError = (response?.status === 422 && problem?.message) || 'The layout could not be saved. Check your connection and try again.';
            }

            this.saving = false;
        },

        toggleLog() {
            this.logOpen = !this.logOpen;
            remember('console.log-open', this.logOpen);
        },

        /** @param height in pixels, or null for the standard height */
        setLogHeight(height: number | null) {
            this.logHeight = height === null ? null : Math.round(Math.max(LOG_MIN_HEIGHT, Math.min(height, innerHeight - LOG_MARGIN)));
            remember('console.log-height', this.logHeight);
        },

        logStyles(): string {
            if (!this.logOpen) {
                return 'height: auto';
            }

            return this.logHeight === null ? '' : `height: min(${this.logHeight}px, 100dvh - ${LOG_MARGIN}px)`;
        },

        resizeLog(event: PointerEvent) {
            const handle = event.currentTarget as HTMLElement;
            const height = handle.parentElement!.offsetHeight;
            // The handle is at the bottom of the log, which grows downwards
            const move = ({ clientY }: PointerEvent) => this.setLogHeight(height + clientY - event.clientY);

            handle.setPointerCapture(event.pointerId);
            handle.addEventListener('pointermove', move);
            handle.addEventListener('lostpointercapture', () => handle.removeEventListener('pointermove', move), { once: true });
        },

        nudgeLog(by: number, event: KeyboardEvent) {
            this.setLogHeight((event.currentTarget as HTMLElement).parentElement!.offsetHeight + by);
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
            this.saveSettings({ collapsed: this.collapsed });
        },

        /** A collapsed group only shows the cards that something is happening on. */
        /** The dot and status of a row in a collapsed group's summary, coloured as its card */
        summaryStyle(card: Card): string {
            const look = this.look(card);

            if (look === 'clear' || look === 'hang-clear') {
                return `--dot: ${hex(CLEAR_ALERT)}; --dot-border: ${hex(CLEAR_ALERT)}; --status-fill: ${hex(CLEAR_ALERT_FILL)}; --status-border: ${hex(CLEAR_ALERT_FILL)}; --status-text: #ffffff`;
            }

            const status = paint(look, this.dark);
            const dot = paint(look === 'encrypted' || look === 'hang-encrypted' ? 'encrypted' : 'active', this.dark);

            return `--dot: ${dot.fill}; --dot-border: ${dot.border}; --status-fill: ${status.fill}; --status-border: ${status.border}; --status-text: ${status.text}`;
        },

        groupStyle(group: Group): string {
            const span = this.isCollapsed(group) ? 1 : Math.max(1, Math.ceil(group.cards.length / CARDS_PER_COLUMN));

            return `grid-column: span ${Math.min(span, this.columns)}`;
        },

        cardStyle(card: Card): string {
            const colors = paint(this.look(card), this.dark);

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

        channelTitle,
        channelDetails,
        channelState,
        instanceState,
        channelLabel: (channel: Channel): string => CHANNEL_LABELS[channelState(channel)],
        instanceLabel: (instance: Instance): string => (instance.online ? CHANNEL_LABELS[instanceState(instance)] : 'Not connected'),

        logStyle(call: Call): string {
            const card = this.board.cardOf(call);

            return card ? `color: ${ink(card.talkgroup.color, card.talkgroup.id, this.dark)}` : '';
        },

        logTime: (call: Call): string => new Date(call.started_at).toLocaleTimeString([], { hour12: false }),

        /** With more than one sdrtrunk, those that heard the call, else the site that sdrtrunk names */
        logSite(call: Call): string {
            if (this.instances.length < 2) {
                return call.site ?? '';
            }

            return (call.instance_ids ?? [call.instance_id])
                .map((id) => this.instances.find((instance) => instance.id === id)?.name)
                .filter((name) => name !== undefined)
                .join(', ');
        },

        /** The name, and the radio system when the layout has talkgroups of more than one */
        talkgroupTitle(talkgroup: Talkgroup): string {
            const systems = new Set(this.board.groups.flatMap((group) => group.cards.map((card) => card.talkgroup.system)));

            return systems.size > 1 && talkgroup.system ? `${talkgroup.name} – ${talkgroup.system}` : talkgroup.name;
        },

        logStatus(call: Call): string {
            if (call.encrypted) {
                return 'ENCRYPTED';
            }

            if (call.clear_alert) {
                return 'CLEAR';
            }

            if (call.active) {
                return 'RX';
            }

            const gaps = this.gaps[call.id] ?? 0;

            return gaps > 0 ? `${gaps} ${gaps === 1 ? 'gap' : 'gaps'}` : '';
        },

        logDuration: (call: Call): string => (call.active ? '' : `${Math.max(1, Math.round(call.duration_ms / 1000))} s`),

        talker,
    };
}
