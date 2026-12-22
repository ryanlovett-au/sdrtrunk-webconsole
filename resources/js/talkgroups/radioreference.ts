import { parseTable } from './sheet';
import { LISTEN_DO_NOT_MONITOR, parseProtocol, parseTalkgroups, PROTOCOLS, type Row } from './values';

/**
 * Talkgroups pasted from a RadioReference.com talkgroup table, as sdrtrunk's desktop console reads them
 * (RadioReferenceTable and RadioReferenceImport there), and the plan for adding them to the talkgroup editor.
 *
 * A table is recognised by a header row naming a decimal or hex talkgroup column and an alpha tag or description
 * column, or without one by its rows: a decimal talkgroup, the same number in hex, then a mode code. A row with one
 * value is a category heading for the rows after it.
 */

export type Mode = 'A' | 'D' | 'DE' | 'De' | 'T' | 'TE' | 'Te' | 'M';

export interface Talkgroup {
    line: number;
    talkgroup: number;
    mode: Mode | null;
    modeText: string;
    alphaTag: string;
    description: string;
    tag: string;
    category: string;
}

type Field = 'decimal' | 'hex' | 'mode' | 'alphaTag' | 'description' | 'tag' | 'category';

const HEADERS: Record<Field, string[]> = {
    decimal: ['dec', 'decimal', 'decid', 'dectg', 'tgdec', 'decimalid'],
    hex: ['hex', 'hexid', 'hextg', 'tghex'],
    mode: ['mode'],
    alphaTag: ['alphatag', 'alpha', 'alphanumerictag'],
    description: ['description', 'desc'],
    tag: ['tag', 'tags', 'servicetag'],
    category: ['category', 'group', 'talkgroupcategory', 'tgcategory', 'talkgroupgroup', 'agency'],
};

/** Category headings copied from RadioReference end with the label of the table's Copy button */
const COPY_BUTTON = /\s+Copy\s*$/;

const clean = (value: string | undefined): string => (value ?? '').replace(/ /g, ' ').trim();

/**
 * A RadioReference mode: D (digital), T (TDMA), A (analog) or M (mixed), with E for encryption all the time and e for
 * some of the time. Newer pages write the encryption as a separate ENC (or enc) and older ones a bare E.
 */
export function parseMode(text: string): Mode | null {
    let code = clean(text).replace(/\s+/g, ' ');
    const parts = code.split(' ');

    if (code === '') {
        return null;
    }

    if (parts.length === 2 && parts[1].toLowerCase() === 'enc') {
        code = parts[0].toUpperCase() + (parts[1] === 'ENC' ? 'E' : 'e');
    } else if (parts.length !== 1) {
        return null;
    }

    if (code.toUpperCase() === 'E') {
        return 'DE';
    }

    if (code.toUpperCase() === 'TDE') {
        code = `T${code[2]}`;
    }

    const base = code[0].toUpperCase();
    const encryption = code.slice(1);

    if (encryption === '') {
        return (['A', 'D', 'T', 'M'] as const).find((mode) => mode === base) ?? null;
    }

    if (encryption.length === 1 && (base === 'D' || base === 'T') && (encryption === 'E' || encryption === 'e')) {
        return `${base}${encryption}` as Mode;
    }

    return null;
}

export const isEncrypted = (mode: Mode | null): boolean => mode === 'DE' || mode === 'TE';

function parseDecimal(text: string): number | null {
    return /^\d{1,9}$/.test(text) ? Number(text) : null;
}

function parseHex(text: string): number | null {
    const value = text.toLowerCase().replace(/^0x/, '');

    return /^[0-9a-f]{1,7}$/.test(value) ? Number.parseInt(value, 16) : null;
}

function parseHeader(cells: string[]): Partial<Record<Field, number>> | null {
    const columns: Partial<Record<Field, number>> = {};

    cells.forEach((cell, index) => {
        const normalized = cell.toLowerCase().replace(/[^a-z0-9]/g, '');
        const field = (Object.keys(HEADERS) as Field[]).find((candidate) => HEADERS[candidate].includes(normalized));

        if (field && columns[field] === undefined) {
            columns[field] = index;
        }
    });

    const hasTalkgroup = columns.decimal !== undefined || columns.hex !== undefined;
    const hasName = columns.alphaTag !== undefined || columns.description !== undefined;

    return hasTalkgroup && hasName && Object.keys(columns).length >= 3 ? columns : null;
}

/** The talkgroups of a RadioReference table, or none when the text isn't one. */
export function parseRadioReference(text: string): Talkgroup[] {
    const talkgroups: Talkgroup[] = [];
    let columns: Partial<Record<Field, number>> | null = null;
    let category = '';

    parseTable(text).forEach((record, index) => {
        const cells = record.map(clean);
        const filled = cells.filter((cell) => cell !== '');

        if (filled.length === 0) {
            return;
        }

        const header = parseHeader(cells);

        if (header) {
            columns = header;

            return;
        }

        const row = filled.length > 1 ? ((columns && withColumns(index + 1, cells, columns, category)) ?? byPattern(index + 1, cells, category)) : null;

        if (row) {
            talkgroups.push(row);
        } else if (filled.length === 1) {
            category = filled[0].replace(COPY_BUTTON, '').trim();
        }
    });

    return talkgroups;
}

function withColumns(line: number, cells: string[], columns: Partial<Record<Field, number>>, category: string): Talkgroup | null {
    const get = (field: Field): string => (columns[field] === undefined ? '' : (cells[columns[field]] ?? ''));
    const talkgroup = columns.decimal !== undefined ? parseDecimal(get('decimal')) : parseHex(get('hex'));

    if (talkgroup === null) {
        return null;
    }

    return {
        line,
        talkgroup,
        mode: parseMode(get('mode')),
        modeText: get('mode'),
        alphaTag: get('alphaTag'),
        description: get('description'),
        tag: get('tag'),
        category: get('category') || category,
    };
}

function byPattern(line: number, cells: string[], category: string): Talkgroup | null {
    for (let index = 0; index + 2 < cells.length; index++) {
        const talkgroup = parseDecimal(cells[index]);
        const mode = parseMode(cells[index + 2]);

        if (talkgroup !== null && parseHex(cells[index + 1]) === talkgroup && mode !== null) {
            return {
                line,
                talkgroup,
                mode,
                modeText: cells[index + 2],
                alphaTag: cells[index + 3] ?? '',
                description: cells[index + 4] ?? '',
                tag: cells[index + 5] ?? '',
                category,
            };
        }
    }

    return null;
}

/*
 * The plan
 */

export interface Options {
    list: string;
    /** sdrtrunk's name, for example APCO25 */
    protocol: string;
    name: 'description' | 'alphaTag';
    group: 'tag' | 'category' | 'none';
    existing: 'skip' | 'update';
    encrypted: 'import' | 'doNotMonitor' | 'skip';
}

export const DEFAULT_OPTIONS: Options = { list: '', protocol: 'APCO25', name: 'description', group: 'tag', existing: 'skip', encrypted: 'import' };

export type Action = 'add' | 'update' | 'duplicate' | 'unchanged' | 'encrypted' | 'invalid';

export interface PlannedRow {
    source: Talkgroup;
    name: string;
    group: string;
    action: Action;
    /** The row of the editor that has the talkgroup already */
    existing: string | null;
    note: string;
    doNotMonitor: boolean;
}

/** The largest talkgroup of a protocol, where it is known */
const LARGEST: Record<string, number> = { APCO25: 65535, DMR: 16777215, NXDN: 65535, TETRA: 16777215 };

export function plan(talkgroups: Talkgroup[], rows: (Row & { key: string; deleted?: boolean })[], options: Options): PlannedRow[] {
    const list = options.list.trim().toLowerCase();
    const label = PROTOCOLS[options.protocol];
    const existing = new Map<number, Row & { key: string }>();

    for (const row of rows) {
        if (!row.deleted && row.list.trim().toLowerCase() === list && parseProtocol(row.protocol) === options.protocol) {
            for (const [first, last] of parseTalkgroups(row.talkgroup) ?? []) {
                if (first === last && !existing.has(first)) {
                    existing.set(first, row);
                }
            }
        }
    }

    const firstLines = new Map<number, number>();

    return talkgroups.map((source): PlannedRow => {
        const name = nameOf(source, options);
        const group = options.group === 'none' ? '' : clean(options.group === 'tag' ? source.tag : source.category);
        const match = existing.get(source.talkgroup) ?? null;
        const firstLine = firstLines.get(source.talkgroup);
        const planned = { source, name, group, existing: match?.key ?? null, doNotMonitor: false };

        if (firstLine === undefined) {
            firstLines.set(source.talkgroup, source.line);
        } else {
            return { ...planned, action: 'duplicate', note: `Also on line ${firstLine}` };
        }

        if (source.talkgroup > (LARGEST[options.protocol] ?? Number.MAX_SAFE_INTEGER)) {
            return { ...planned, action: 'invalid', note: `Too large for ${label}` };
        }

        if (isEncrypted(source.mode) && options.encrypted === 'skip') {
            return { ...planned, action: 'encrypted', note: `Encrypted (${source.mode})` };
        }

        if (match) {
            if (options.existing === 'skip') {
                return { ...planned, action: 'duplicate', note: `“${match.name}” has this talkgroup` };
            }

            const changed = match.name !== name || match.group.trim() !== group;

            return { ...planned, action: changed ? 'update' : 'unchanged', note: changed ? `Updates “${match.name}”` : '' };
        }

        return { ...planned, action: 'add', note: '', doNotMonitor: isEncrypted(source.mode) && options.encrypted === 'doNotMonitor' };
    });
}

function nameOf(source: Talkgroup, options: Options): string {
    const [primary, secondary] = options.name === 'alphaTag' ? [source.alphaTag, source.description] : [source.description, source.alphaTag];

    return clean(primary) || clean(secondary) || `TG ${source.talkgroup}`;
}

/** New rows for the editor, for the planned rows that are added */
export function newRows(planned: PlannedRow[], options: Options): Partial<Row>[] {
    return planned
        .filter((row) => row.action === 'add')
        .map((row) => ({
            list: options.list.trim(),
            group: row.group,
            name: row.name,
            protocol: PROTOCOLS[options.protocol],
            talkgroup: String(row.source.talkgroup),
            ...(row.doNotMonitor ? { listen: LISTEN_DO_NOT_MONITOR } : {}),
        }));
}
