/** What the relay sends. The protocol is described in docs/protocol.md. */
export interface Party {
    value: number | null;
    label: string | null;
    alias: string | null;
}

export interface Call {
    id: number;
    instance_id: string;
    talkgroup_ids: string[];
    active: boolean;
    started_at: number;
    duration_ms: number;
    encrypted: boolean;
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
}

export interface Layout {
    groups: { id: string; name: string; cards: { talkgroup: Talkgroup }[] }[];
}

export interface ConsoleConfig {
    layout: Layout;
    layoutUrl: string;
    ticketUrl: string;
    relayUrl: string | null;
}
