import type { CardState } from './colors';
import type { Call, Layout, Talkgroup } from './types';

/** How long a card shows that a call just ended */
const HANG_MS = 2000;

const RECENT_TALKERS = 3;

/** Rows in the summary of a collapsed group */
const SUMMARY_ROWS = 4;

/** As many calls as the relay keeps */
const LOG_LENGTH = 200;

export interface Card {
    talkgroup: Talkgroup;
    state: CardState;
    talker: string;
    site: string;
    recent: string[];
    /** The level meter, from 0 to 1 */
    level: number;
    /** When the card last stopped being idle */
    since: number;
}

/** What a collapsed group shows instead of its cards. */
export interface Summary {
    /** The cards that aren't idle, longest first, so that rows don't jump about */
    rows: Card[];
    /** Cards that aren't idle and have no row */
    more: number;
}

export interface Group {
    id: string;
    name: string;
    /** The number of its column, in a layout that has them */
    column: number;
    cards: Card[];
}

/**
 * The cards and the activity log, and what each call does to them.
 *
 * Has no knowledge of the page or the connection. The page makes it reactive, so changes to a card show by themselves.
 */
export class Board {
    groups: Group[] = [];

    /** Newest first */
    log: Call[] = [];

    private cards: Record<string, Card> = {};

    /** Group ids by talkgroup id */
    private groupIds: Record<string, string> = {};

    private hangTimers: Record<string, ReturnType<typeof setTimeout>> = {};

    /** Shows a layout. Cards that were already there keep what they show. */
    setLayout(layout: Layout): void {
        const previous = this.cards;
        this.cards = {};
        this.groupIds = {};

        this.groups = layout.groups.map((group) => ({
            id: group.id,
            name: group.name,
            column: group.column ?? 0,
            cards: group.cards.filter(({ talkgroup }) => talkgroup.available).map(({ talkgroup }) => {
                this.cards[talkgroup.id] = { ...(previous[talkgroup.id] ?? idleCard(talkgroup)), talkgroup };
                this.groupIds[talkgroup.id] = group.id;

                return this.cards[talkgroup.id];
            }),
        }));

        // The groups are read back, because the page's reactive copies are what later changes have to be made to
        for (const group of this.groups) {
            for (const card of group.cards) {
                this.cards[card.talkgroup.id] = card;
            }
        }

        // Cards that weren't there before may have a call already
        for (const id of this.talkgroupIds()) {
            if (!(id in previous)) {
                this.refresh(id, false);
            }
        }
    }

    talkgroupIds(): string[] {
        return Object.keys(this.cards);
    }

    /** Replaces every call, which happens after connecting and when the choice of calls changes. */
    setCalls(calls: Call[]): void {
        this.log = [...calls].reverse().slice(0, LOG_LENGTH);

        for (const id of this.talkgroupIds()) {
            this.stopHang(id);
            this.refresh(id, false);
        }
    }

    updateCall(call: Call): void {
        const index = this.log.findIndex((entry) => entry.id === call.id);
        const before = index >= 0 ? this.log[index].talkgroup_ids : [];

        if (index >= 0) {
            this.log[index] = call;
        } else {
            this.log.unshift(call);
            this.log.length = Math.min(this.log.length, LOG_LENGTH);
        }

        this.refreshAll([...before, ...call.talkgroup_ids]);
    }

    removeCall(id: number): void {
        const index = this.log.findIndex((entry) => entry.id === id);

        if (index >= 0) {
            const [removed] = this.log.splice(index, 1);
            this.refreshAll(removed.talkgroup_ids);
        }
    }

    /** The cards of a call: more than one when talkgroups are patched together. */
    cardsOf(call: Call): Card[] {
        return call.talkgroup_ids.filter((id) => id in this.cards).map((id) => this.cards[id]);
    }

    call(id: number): Call | undefined {
        return this.log.find((entry) => entry.id === id);
    }

    isOnBoard(call: Call): boolean {
        return this.cardOf(call) !== undefined;
    }

    /** The talkgroup of the first card the call lights up. */
    cardOf(call: Call): Card | undefined {
        const id = call.talkgroup_ids.find((talkgroupId) => talkgroupId in this.cards);

        return id === undefined ? undefined : this.cards[id];
    }

    /** What the activity log calls the talkgroup of a call. */
    label(call: Call): string {
        const card = this.cardOf(call);

        if (card) {
            return `${this.groupOf(card)?.name} – ${card.talkgroup.name}`;
        }

        return call.to.alias ?? call.to.label ?? 'Unknown';
    }

    groupOf(card: Card): Group | undefined {
        const id = this.groupIds[card.talkgroup.id];

        return this.groups.find((group) => group.id === id);
    }

    activeCount(group: Group): number {
        return group.cards.filter(isLive).length;
    }

    summary(group: Group): Summary {
        // The sort keeps the order of the layout for cards that started together
        const busy = group.cards.filter((card) => card.state !== 'idle').sort((a, b) => a.since - b.since);

        return { rows: busy.slice(0, SUMMARY_ROWS), more: Math.max(0, busy.length - SUMMARY_ROWS) };
    }

    private refreshAll(talkgroupIds: string[]): void {
        for (const id of new Set(talkgroupIds)) {
            if (id in this.cards) {
                this.refresh(id, true);
            }
        }
    }

    private refresh(id: string, hang: boolean): void {
        const card = this.cards[id];
        const calls = this.log.filter((call) => call.talkgroup_ids.includes(id));
        const current = calls.find((call) => call.active);

        card.recent = [...new Set(calls.map(talker).filter((name) => name !== ''))].slice(0, RECENT_TALKERS);

        if (current) {
            if (card.state === 'idle') {
                card.since = Date.now();
            }

            this.stopHang(id);
            card.state = current.encrypted ? 'encrypted' : current.clear_alert ? 'clear' : 'active';
            card.talker = talker(current);
            card.site = current.site ?? '';
        } else if (hang && isLive(card)) {
            card.state = card.state === 'encrypted' ? 'hang-encrypted' : card.state === 'clear' ? 'hang-clear' : 'hang';
            this.hangTimers[id] = setTimeout(() => this.idle(id), HANG_MS);
        } else if (!(id in this.hangTimers)) {
            this.idle(id);
        }
    }

    private idle(id: string): void {
        delete this.hangTimers[id];

        // The layout may have changed while the card was hanging
        if (id in this.cards) {
            Object.assign(this.cards[id], { state: 'idle', talker: '', site: '', level: 0 });
        }
    }

    private stopHang(id: string): void {
        clearTimeout(this.hangTimers[id]);
        delete this.hangTimers[id];
    }
}

/** Receiving right now, as opposed to idle or just finished. */
export function isLive(card: Card): boolean {
    return card.state === 'active' || card.state === 'encrypted' || card.state === 'clear';
}

export function talker(call: Call): string {
    return call.from.alias ?? call.from.label ?? '';
}

function idleCard(talkgroup: Talkgroup): Card {
    return { talkgroup, state: 'idle', talker: '', site: '', recent: [], level: 0, since: 0 };
}
