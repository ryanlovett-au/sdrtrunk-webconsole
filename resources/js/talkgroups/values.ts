/**
 * The columns of the talkgroup editor and the values they take, as in sdrtrunk's desktop alias sheet. The app checks
 * them again when saving, see App\Sdrtrunk\AliasSheet.
 */
export const COLUMNS = ['list', 'group', 'name', 'protocol', 'talkgroup', 'color', 'icon', 'listen', 'record', 'stream'] as const;

export type Column = (typeof COLUMNS)[number];

export const LABELS: Record<Column, string> = {
    list: 'Alias list',
    group: 'Group',
    name: 'Name',
    protocol: 'Protocol',
    talkgroup: 'Talkgroup',
    color: 'Colour',
    icon: 'Icon',
    listen: 'Listen',
    record: 'Record',
    stream: 'Stream',
};

/** Talkgroup protocols, by sdrtrunk's name, with the label it shows */
export const PROTOCOLS: Record<string, string> = {
    AM: 'AM',
    APCO25: 'APCO-25',
    DMR: 'DMR',
    DPMR: 'dPMR',
    EDACS: 'EDACS',
    FLEETSYNC: 'Fleetsync',
    LTR: 'LTR',
    LTR_NET: 'LTR-Net',
    MOTOROLA_TYPE_II: 'Motorola Type II',
    MPT1327: 'MPT-1327',
    NBFM: 'NBFM',
    NXDN: 'NXDN',
    PASSPORT: 'Passport',
    TETRA: 'TETRA',
    YSF: 'YSF',
};

export const LISTEN_DEFAULT = 'Default';
export const LISTEN_DO_NOT_MONITOR = 'Do not monitor';
export const YES = 'Yes';
export const NO = 'No';

const DO_NOT_MONITOR = -1;
const DEFAULT_PRIORITY = 100;

export interface Row extends Record<Column, string> {
    /** sdrtrunk's alias id, or null for an alias that isn't saved yet */
    id: number | null;
    /** Columns that can't be changed here, because the alias has talkgroups that they can't show */
    locked: Column[];
}

function normalize(text: string): string {
    return text.trim().toLowerCase().replace(/[ \-_]/g, '');
}

/** sdrtrunk's name for a protocol, from its label, its name or a common way of writing it. */
export function parseProtocol(text: string): string | null {
    const normalized = normalize(text);

    if (['p25', 'p25p1', 'p25p2', 'p25phase1', 'p25phase2', 'apco25p2', 'apco25phase2', 'apco25phase1'].includes(normalized)) {
        return 'APCO25';
    }

    return Object.entries(PROTOCOLS).find(([name, label]) => normalized === normalize(name) || normalized === normalize(label))?.[0] ?? null;
}

export function parseListen(text: string): number | null {
    const normalized = normalize(text);

    if (text.trim() === '-1' || ['donotmonitor', 'dontmonitor', 'mute', 'muted', 'off', 'no', 'none'].includes(normalized)) {
        return DO_NOT_MONITOR;
    }

    if (['', 'default', 'yes', 'on'].includes(normalized)) {
        return DEFAULT_PRIORITY;
    }

    const match = /^(?:priority|p)?(\d+)$/.exec(normalized);
    const priority = match ? Number(match[1]) : 0;

    return priority >= 1 && priority <= DEFAULT_PRIORITY ? priority : null;
}

export function formatListen(priority: number): string {
    if (priority === DO_NOT_MONITOR) {
        return LISTEN_DO_NOT_MONITOR;
    }

    return priority >= 1 && priority < DEFAULT_PRIORITY ? `Priority ${priority}` : LISTEN_DEFAULT;
}

export function parseYesNo(text: string): boolean | null {
    const normalized = normalize(text);

    if (['yes', 'y', 'true', '1', 'x', 'on', 'record', '✓'].includes(normalized)) {
        return true;
    }

    return ['', 'no', 'n', 'false', '0', 'off'].includes(normalized) ? false : null;
}

/** Talkgroup numbers and ranges, for example "101, 200-299", as the first and last number of each. */
export function parseTalkgroups(text: string): [number, number][] | null {
    const talkgroups: [number, number][] = [];

    for (const part of text.split(/[,;]/).map((value) => value.trim())) {
        if (part === '') {
            continue;
        }

        const match = /^(\d{1,9})\s*(?:[-–]\s*(\d{1,9}))?$/.exec(part);

        if (!match) {
            return null;
        }

        const [first, last] = [Number(match[1]), Number(match[2] ?? match[1])];

        if (last < first) {
            return null;
        }

        talkgroups.push([first, last]);
    }

    return talkgroups;
}

/** What is wrong with a value of a row, if anything. */
export function problem(row: Row, column: Column): string | null {
    const value = row[column];

    switch (column) {
        case 'name':
            return value.trim() === '' ? 'A name is required.' : null;
        case 'list':
            return value.trim() === '' ? 'An alias list is required.' : null;
        case 'protocol':
            return value.trim() !== '' && parseProtocol(value) === null ? `“${value}” is not a talkgroup protocol.` : null;
        case 'talkgroup':
            if (row.locked.includes('talkgroup')) {
                return null;
            }

            if (parseTalkgroups(value) === null) {
                return 'Use talkgroup numbers or ranges, for example “101, 200-299”.';
            }

            return value.trim() !== '' && row.protocol.trim() === '' ? 'Choose the protocol of the talkgroup.' : null;
        case 'color':
            return value.trim() !== '' && !/^#?[0-9a-f]{6}$/i.test(value.trim()) ? 'Use a colour such as #ff8800.' : null;
        case 'listen':
            return parseListen(value) === null ? 'Use Default, Do not monitor or Priority 1 to 99.' : null;
        case 'record':
            return parseYesNo(value) === null ? 'Use Yes or No.' : null;
        default:
            return null;
    }
}

/** A value as the column shows it, for example "p25" as "APCO-25", or the value itself when it isn't valid. */
export function tidy(column: Column, value: string): string {
    const text = value.trim();

    switch (column) {
        case 'protocol': {
            const protocol = parseProtocol(text);

            return protocol ? PROTOCOLS[protocol] : text;
        }
        case 'talkgroup': {
            const talkgroups = parseTalkgroups(text);

            return talkgroups ? talkgroups.map(([first, last]) => (first === last ? `${first}` : `${first}-${last}`)).join(', ') : text;
        }
        case 'color':
            return /^#?[0-9a-f]{6}$/i.test(text) ? `#${text.replace('#', '').toLowerCase()}` : text;
        case 'listen': {
            const priority = parseListen(text);

            return priority === null ? text : formatListen(priority);
        }
        case 'record': {
            const record = parseYesNo(text);

            return record === null ? text : record ? YES : NO;
        }
        case 'stream':
            return [
                ...new Set(
                    text
                        .split(';')
                        .map((channel) => channel.trim())
                        .filter((channel) => channel !== ''),
                ),
            ].join('; ');
        default:
            return text;
    }
}

/** Choices to offer while typing, for the columns that have a fixed set. */
export const CHOICES: Partial<Record<Column, string[]>> = {
    protocol: Object.values(PROTOCOLS),
    listen: [LISTEN_DEFAULT, LISTEN_DO_NOT_MONITOR, ...Array.from({ length: 10 }, (_, index) => `Priority ${index + 1}`)],
    record: [YES, NO],
};
