import { COLUMNS, type Column, LISTEN_DEFAULT, NO, problem, type Row, tidy } from './values';

/**
 * The talkgroup editor's rows and what was done to them, until it is saved: editing, copying and pasting (as tab
 * separated text, which spreadsheets use), filling down, deleting and undoing. Positions are in the rows that are
 * shown, which the filter decides.
 */
export interface SheetRow extends Row {
    key: string;
    deleted: boolean;
    /** Why sdrtrunk didn't take the last change */
    error: string | null;
}

/** Rows and columns, both inclusive, of the rows that are shown */
export interface Range {
    top: number;
    left: number;
    bottom: number;
    right: number;
}

/** What is sent to the app to save, see App\Actions\Talkgroups\SaveAliasChanges */
export interface Change {
    key: string;
    id: number | null;
    values: Partial<Record<Column, string>>;
    delete: boolean;
}

export interface Result {
    key: string;
    row: Row | null;
    error: string | null;
}

interface Step {
    cells: { key: string; column: Column; before: string; after: string }[];
    deleted: { key: string; before: boolean }[];
    added: SheetRow[];
    /** Where the added rows go */
    at?: number;
}

/** Undo goes back this many steps */
const STEPS_KEPT = 200;

const sortKey = (row: Row): string => [row.list, row.group, row.name].join('\u0000').toLowerCase();

export class Sheet {
    rows: SheetRow[] = [];

    /** The rows that are shown */
    view: SheetRow[] = [];

    filter = '';

    private original = new Map<string, Row>();

    private undone: Step[] = [];

    private redone: Step[] = [];

    private lastKey = 0;

    constructor(rows: Row[] = []) {
        this.load(rows);
    }

    /** Starts again from what sdrtrunk has. */
    load(rows: Row[]): void {
        this.rows = [...rows].sort((a, b) => sortKey(a).localeCompare(sortKey(b))).map((row) => this.sheetRow(row));
        this.original = new Map(this.rows.map((row) => [row.key, { ...row }]));
        this.undone = [];
        this.redone = [];
        this.refresh();
    }

    setFilter(filter: string): void {
        this.filter = filter;
        this.refresh();
    }

    get canUndo(): boolean {
        return this.undone.length > 0;
    }

    get canRedo(): boolean {
        return this.redone.length > 0;
    }

    isChanged(row: SheetRow, column: Column): boolean {
        const original = this.original.get(row.key);

        return original === undefined || original[column] !== row[column];
    }

    problem(row: SheetRow, column: Column): string | null {
        return row.deleted ? null : problem(row, column);
    }

    /** Cells that can't be saved as they are */
    problems(): number {
        return this.rows.reduce((count, row) => count + COLUMNS.filter((column) => this.problem(row, column) !== null).length, 0);
    }

    isLocked(row: SheetRow, column: Column): boolean {
        return row.locked.includes(column);
    }

    edit(index: number, column: Column, value: string): void {
        const row = this.view[index];

        if (row) {
            this.apply({ cells: this.cellChanges([[row, column, value]]), deleted: [], added: [] });
        }
    }

    clear(range: Range): void {
        const empty = (column: Column): string => (column === 'listen' ? LISTEN_DEFAULT : column === 'record' ? NO : '');

        this.apply({ cells: this.cellChanges(this.cells(range).map(([row, column]) => [row, column, empty(column)])), deleted: [], added: [] });
    }

    /** Copies the top row of the range into the rest of it. */
    fillDown(range: Range): void {
        const top = this.view[range.top];
        const cells = this.cells({ ...range, top: range.top + 1 }).map(([row, column]): [SheetRow, Column, string] => [row, column, top[column]]);

        this.apply({ cells: this.cellChanges(cells), deleted: [], added: [] });
    }

    copy(range: Range): string {
        const lines: string[] = [];

        for (let index = range.top; index <= range.bottom; index++) {
            lines.push(this.columns(range).map((column) => quote(this.view[index]?.[column] ?? '')).join('\t'));
        }

        return lines.join('\n');
    }

    /**
     * Pastes text from a spreadsheet at the top left of the range, adding rows when it runs past the last one. One
     * value fills the whole range.
     *
     * @returns the range that was pasted into
     */
    paste(text: string, range: Range): Range {
        const table = parseTable(text);

        if (table.length === 0) {
            return range;
        }

        if (table.length === 1 && table[0].length === 1) {
            const value = table[0][0];
            this.apply({ cells: this.cellChanges(this.cells(range).map(([row, column]) => [row, column, value])), deleted: [], added: [] });

            return range;
        }

        const added: SheetRow[] = [];
        const cells: [SheetRow, Column, string][] = [];

        table.forEach((values, offset) => {
            let row = this.view[range.top + offset];

            if (!row) {
                row = this.newRow(this.view[range.top + offset - 1] ?? null);
                added.push(row);
            }

            values.forEach((value, column) => {
                const name = COLUMNS[range.left + column];

                if (name) {
                    cells.push([row, name, value]);
                }
            });
        });

        // One step, so that one undo takes back the whole paste
        this.apply({ cells: this.cellChanges(cells), deleted: [], added });

        const width = Math.max(...table.map((values) => values.length));

        return { top: range.top, left: range.left, bottom: range.top + table.length - 1, right: Math.min(COLUMNS.length - 1, range.left + width - 1) };
    }

    /**
     * Adds a row below the one given, with its alias list, group and protocol, as a new alias of the same kind.
     *
     * @returns where it is shown
     */
    addRow(after: number | null): number {
        const like = after === null ? null : (this.view[after] ?? null);
        const row = this.newRow(like);
        const index = like ? this.rows.indexOf(like) + 1 : this.rows.length;

        this.apply({ cells: [], deleted: [], added: [row] }, index);

        return this.view.indexOf(row);
    }

    /**
     * Adds rows and changes others in one step, as an import does.
     *
     * @param updates  values by column, for rows by key
     */
    importRows(added: Partial<Record<Column, string>>[], updates: { key: string; values: Partial<Record<Column, string>> }[]): void {
        const rows = added.map((values) => {
            const row = this.newRow(null);

            for (const [column, value] of Object.entries(values) as [Column, string][]) {
                row[column] = tidy(column, value);
            }

            return row;
        });

        const cells = updates.flatMap(({ key, values }): [SheetRow, Column, string][] => {
            const row = this.rows.find((candidate) => candidate.key === key);

            return row ? (Object.entries(values) as [Column, string][]).map(([column, value]) => [row, column, value]) : [];
        });

        this.apply({ cells: this.cellChanges(cells), deleted: [], added: rows });
    }

    /** Marks the rows to be deleted on saving, or takes them back when they all are already. */
    toggleDeleted(range: Range): void {
        const rows = this.view.slice(range.top, range.bottom + 1);
        const deleted = !rows.every((row) => row.deleted);

        this.apply({ cells: [], deleted: rows.filter((row) => row.deleted !== deleted).map((row) => ({ key: row.key, before: row.deleted })), added: [] });
    }

    undo(): void {
        const step = this.undone.pop();

        if (!step) {
            return;
        }

        [...step.cells].reverse().forEach(({ key, column, before }) => this.setCell(key, column, before));
        step.deleted.forEach(({ key, before }) => this.setDeleted(key, before));
        this.rows = this.rows.filter((row) => !step.added.includes(row));
        this.redone.push(step);
        this.refresh();
    }

    redo(): void {
        const step = this.redone.pop();

        if (step) {
            this.apply(step, undefined, false);
        }
    }

    /** What to send to sdrtrunk. */
    changes(): Change[] {
        return this.rows.flatMap((row): Change[] => {
            if (row.id === null) {
                return row.deleted ? [] : [{ key: row.key, id: null, values: Object.fromEntries(COLUMNS.map((column) => [column, row[column]])), delete: false }];
            }

            if (row.deleted) {
                return [{ key: row.key, id: row.id, values: {}, delete: true }];
            }

            const values = Object.fromEntries(COLUMNS.filter((column) => this.isChanged(row, column)).map((column) => [column, row[column]]));

            return Object.keys(values).length > 0 ? [{ key: row.key, id: row.id, values, delete: false }] : [];
        });
    }

    /**
     * Takes in what saving did. A saved row now has sdrtrunk's values, a deleted one is gone, and one that failed keeps
     * its changes and the reason. Undo can't go back past a save.
     */
    saved(results: Result[]): void {
        for (const { key, row, error } of results) {
            const index = this.rows.findIndex((candidate) => candidate.key === key);

            if (index < 0) {
                continue;
            }

            if (error !== null) {
                this.rows[index].error = error;
            } else if (row === null) {
                this.rows.splice(index, 1);
                this.original.delete(key);
            } else {
                const saved = this.sheetRow(row, key);
                this.rows[index] = saved;
                this.original.set(key, { ...saved });
            }
        }

        this.undone = [];
        this.redone = [];
        this.refresh();
    }

    private apply(step: Step, index?: number, fresh = true): void {
        if (step.cells.length + step.deleted.length + step.added.length === 0) {
            return;
        }

        if (step.added.length > 0) {
            step.at = index ?? step.at ?? this.rows.length;
            this.rows.splice(step.at, 0, ...step.added.filter((row) => !this.rows.includes(row)));
        }

        step.cells.forEach(({ key, column, after }) => this.setCell(key, column, after));
        step.deleted.forEach(({ key, before }) => this.setDeleted(key, !before));
        this.undone = [...this.undone, step].slice(-STEPS_KEPT);

        if (fresh) {
            this.redone = [];
        }

        this.refresh();
    }

    private cellChanges(cells: [SheetRow, Column, string][]): Step['cells'] {
        return cells
            .filter(([row, column]) => !row.deleted && !this.isLocked(row, column))
            .map(([row, column, value]) => ({ key: row.key, column, before: row[column], after: tidy(column, value) }))
            .filter(({ before, after }) => before !== after);
    }

    private cells(range: Range): [SheetRow, Column][] {
        const cells: [SheetRow, Column][] = [];

        for (let index = range.top; index <= range.bottom; index++) {
            const row = this.view[index];

            if (row) {
                this.columns(range).forEach((column) => cells.push([row, column]));
            }
        }

        return cells;
    }

    private columns(range: Range): Column[] {
        return COLUMNS.slice(range.left, range.right + 1);
    }

    private setCell(key: string, column: Column, value: string): void {
        const row = this.rows.find((candidate) => candidate.key === key);

        if (row) {
            row[column] = value;
            row.error = null;
        }
    }

    private setDeleted(key: string, deleted: boolean): void {
        const row = this.rows.find((candidate) => candidate.key === key);

        if (row) {
            row.deleted = deleted;
        }
    }

    private newRow(like: Row | null): SheetRow {
        const row: Row = {
            id: null,
            list: like?.list ?? '',
            group: like?.group ?? '',
            name: '',
            protocol: like && !like.locked.includes('protocol') ? like.protocol : '',
            talkgroup: '',
            color: '',
            icon: '',
            listen: LISTEN_DEFAULT,
            record: NO,
            stream: '',
            locked: [],
        };

        return this.sheetRow(row);
    }

    private sheetRow(row: Row, key?: string): SheetRow {
        return { ...row, locked: [...row.locked], key: key ?? (row.id !== null ? `alias-${row.id}` : `new-${++this.lastKey}`), deleted: false, error: null };
    }

    /** Rows that aren't saved yet are always shown, so that they don't disappear while they are typed in. */
    private refresh(): void {
        const filter = this.filter.trim().toLowerCase();

        this.view =
            filter === ''
                ? [...this.rows]
                : this.rows.filter((row) => row.id === null || COLUMNS.some((column) => row[column].toLowerCase().includes(filter)));
    }
}

/** A value for tab separated text, quoted as spreadsheets do when it would otherwise be read differently. */
function quote(value: string): string {
    return /[\t\n\r"]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value;
}

/** Tab separated text from a spreadsheet, with quoted values that can contain tabs, line breaks and quotes. */
export function parseTable(text: string): string[][] {
    const table: string[][] = [];
    let row: string[] = [];
    let value = '';
    let quoted = false;

    const source = text.replace(/\r\n?/g, '\n').replace(/\n$/, '');

    for (let index = 0; index < source.length; index++) {
        const char = source[index];

        if (quoted) {
            if (char === '"' && source[index + 1] === '"') {
                value += '"';
                index++;
            } else if (char === '"') {
                quoted = false;
            } else {
                value += char;
            }
        } else if (char === '"' && value === '') {
            quoted = true;
        } else if (char === '\t') {
            row.push(value);
            value = '';
        } else if (char === '\n') {
            row.push(value);
            table.push(row);
            row = [];
            value = '';
        } else {
            value += char;
        }
    }

    if (source !== '') {
        row.push(value);
        table.push(row);
    }

    return table;
}
