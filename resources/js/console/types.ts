import type { CardSettings } from './settings';

/** What the relay sends. The protocol is described in docs/protocol.md. */
export interface Party {
    value: number | null;
    label: string | null;
    alias: string | null;
}

export interface Call {
    id: number;
    /** The sdrtrunk that reported it first */
    instance_id: string;
    /** Every sdrtrunk that heard it. Those of a radio system each report the calls they hear. */
    instance_ids: string[];
    talkgroup_ids: string[];
    active: boolean;
    started_at: number;
    duration_ms: number;
    encrypted: boolean;
    /** In the clear on a talkgroup that is normally encrypted: an encryption slip */
    clear_alert: boolean;
    to: Party;
    patched: number[];
    from: Party;
    protocol: string | null;
    system: string | null;
    site: string | null;
    frequency: number | null;
}

export interface Channel {
    key: string;
    name: string | null;
    system: string | null;
    site: string | null;
    frequency: number | null;
    decoder: string | null;
    state: string | null;
}

export interface Instance {
    id: string;
    name: string;
    online: boolean;
    channels: Channel[];
}

export type RelayMessage =
    | { type: 'ready'; instances: Instance[] }
    | { type: 'calls'; calls: Call[] }
    | { type: 'call'; call: Call }
    | { type: 'call_removed'; id: number }
    | { type: 'instance'; instance: Instance }
    | { type: 'instance_removed'; instance_id: string }
    | { type: 'directory_changed'; instance_id: string }
    | { type: 'pong' };

/** What the app sends. */
export interface Talkgroup {
    id: string;
    name: string;
    numbers: string;
    color: string | null;
    /** False when sdrtrunk no longer has it. Its card then keeps its place in the layout, but isn't shown. */
    available: boolean;
    /** Its group in sdrtrunk, when listing talkgroups */
    group?: string | null;
    /** The radio system, or the sdrtrunk when it has none */
    system?: string;
    /** The same for the talkgroups that the sdrtrunks of a radio system share, which are one talkgroup on the console */
    key?: string;
}

export interface Layout {
    /** Null for the layout everybody starts with */
    id: string | null;
    name: string | null;
    groups: { id: string; name: string; column?: number; cards: { talkgroup: Talkgroup }[] }[];
    /** The width of each column in cards. The standard layout has none, and fits its groups to the screen. */
    columns: number[] | null;
    /** Null when the operator never changed any */
    settings: Partial<ConsoleSettings> | null;
    /** The operator's own layouts */
    saved: { id: string; name: string }[];
}

/** Kept in the operator's account. */
export interface ConsoleSettings {
    layout: string | null;
    cards: Record<string, CardSettings>;
    mutedGroups: string[];
    /** Of each group that isn't at full volume, from 0 to 1 */
    groupVolumes: Record<string, number>;
    collapsed: string[];
}

/** What changed, where a card that is null goes back to the standard settings. */
export type SettingsChanges = Partial<Omit<ConsoleSettings, 'cards'>> & { cards?: Record<string, CardSettings | null> };

export interface ConsoleConfig {
    layout: Layout;
    layoutUrl: string;
    layoutsUrl: string;
    settingsUrl: string;
    talkgroupsUrl: string;
    ticketUrl: string;
    relayUrl: string | null;
}
