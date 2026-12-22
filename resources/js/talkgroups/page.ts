import { type Action, DEFAULT_OPTIONS, newRows, type Options, type PlannedRow, parseRadioReference, plan, type Talkgroup } from './radioreference';
import { type Range, type Result, Sheet, type SheetRow } from './sheet';
import { CHOICES, COLUMNS, type Column, LABELS, PROTOCOLS, type Row } from './values';

/** The Livewire component of the page, see App\Livewire\Admin\Talkgroups */
interface Wire {
    load(): Promise<{ rows: Row[]; writable: boolean; error: string | null }>;
    save(changes: unknown): Promise<Result[]>;
}

interface Cell {
    row: number;
    column: number;
}

/** Each row has the same height, so that only the rows in sight need to be drawn */
const ROW_HEIGHT = 32;

/** Rows drawn above and below those in sight, so that scrolling doesn't show gaps */
const OVERSCAN = 10;

const PAGE_ROWS = 20;

const ACTIONS: Record<Action, string> = {
    add: 'Add',
    update: 'Update',
    duplicate: 'Skip',
    unchanged: 'No change',
    encrypted: 'Skip',
    invalid: 'Skip',
};

/** Flux's modals, see https://fluxui.dev/components/modal */
interface Flux {
    modal(name: string): { show(): void; close(): void };
}

const IMPORT_MODAL = 'radioreference-import';

/**
 * The talkgroup editor: a spreadsheet of sdrtrunk's aliases. Selecting, keyboard and clipboard work as in a
 * spreadsheet, and changes are kept here until they are saved.
 */
export function talkgroupEditor(wire: Wire) {
    const sheet = new Sheet();

    return {
        sheet,
        columns: COLUMNS,
        labels: LABELS,
        choices: CHOICES,
        loading: true,
        saving: false,
        writable: false,
        error: null as string | null,
        message: '',
        filter: '',
        anchor: { row: 0, column: 2 } as Cell,
        focus: { row: 0, column: 2 } as Cell,
        editing: null as { row: number; column: number; value: string } | null,
        dragging: false,
        scrollTop: 0,
        height: 600,
        protocols: PROTOCOLS,
        actions: ACTIONS,
        /** A RadioReference table that is being imported */
        importText: '',
        importOptions: { ...DEFAULT_OPTIONS } as Options,
        $refs: {} as { grid: HTMLElement; input?: HTMLInputElement },
        $nextTick: undefined as unknown as (callback: () => void) => void,
        $flux: undefined as unknown as Flux,

        async init() {
            await this.load();

            window.addEventListener('beforeunload', (event) => {
                if (this.pending() > 0) {
                    event.preventDefault();
                }
            });

            // Livewire's own navigation doesn't unload the page
            document.addEventListener('livewire:navigate', (event) => {
                if (this.pending() > 0 && !window.confirm('Leave without saving your changes to the talkgroups?')) {
                    event.preventDefault();
                }
            });

            window.addEventListener('mouseup', () => (this.dragging = false));
            new ResizeObserver(() => (this.height = this.$refs.grid.clientHeight)).observe(this.$refs.grid);
        },

        async load() {
            if (this.pending() > 0 && !window.confirm('Reload from sdrtrunk, and lose your changes?')) {
                return;
            }

            this.loading = true;
            this.message = '';
            const result = await wire.load();
            this.sheet.load(result.rows);
            this.writable = result.writable;
            this.error = result.error;
            this.loading = false;
            this.editing = null;
            this.select({ row: 0, column: 2 });
        },

        pending(): number {
            return this.sheet.changes().length;
        },

        problems(): number {
            return this.sheet.problems();
        },

        async save() {
            if (this.saving || this.pending() === 0 || this.problems() > 0) {
                return;
            }

            this.commit();
            this.saving = true;
            this.message = '';

            try {
                const results = await wire.save(this.sheet.changes());
                const failed = results.filter((result) => result.error !== null).length;
                this.sheet.saved(results);
                this.message = failed === 0 ? `Saved ${results.length} ${results.length === 1 ? 'change' : 'changes'} to sdrtrunk.` : `${failed} of ${results.length} changes were not saved. Point at a red row to see why.`;
            } catch {
                this.message = 'The changes could not be sent. Check the connection and try again.';
            } finally {
                this.saving = false;
            }
        },

        setFilter(filter: string) {
            this.commit();
            this.sheet.setFilter(filter);
            this.select({ row: 0, column: this.focus.column });
        },

        /*
         * Drawing
         */

        firstShown(): number {
            return Math.max(0, Math.floor(this.scrollTop / ROW_HEIGHT) - OVERSCAN);
        },

        shown(): { row: SheetRow; index: number }[] {
            const first = this.firstShown();
            const last = Math.min(this.sheet.view.length, Math.ceil((this.scrollTop + this.height) / ROW_HEIGHT) + OVERSCAN);

            return this.sheet.view.slice(first, last).map((row, offset) => ({ row, index: first + offset }));
        },

        spacerStyle(): string {
            return `height: ${this.sheet.view.length * ROW_HEIGHT}px`;
        },

        rowStyle(index: number): string {
            return `transform: translateY(${index * ROW_HEIGHT}px)`;
        },

        range(): Range {
            return {
                top: Math.min(this.anchor.row, this.focus.row),
                bottom: Math.max(this.anchor.row, this.focus.row),
                left: Math.min(this.anchor.column, this.focus.column),
                right: Math.max(this.anchor.column, this.focus.column),
            };
        },

        isSelected(index: number, column: number): boolean {
            const range = this.range();

            return index >= range.top && index <= range.bottom && column >= range.left && column <= range.right;
        },

        isFocus(index: number, column: number): boolean {
            return this.focus.row === index && this.focus.column === column;
        },

        isEditing(index: number, column: number): boolean {
            return this.editing?.row === index && this.editing.column === column;
        },

        cellState(row: SheetRow, column: Column): string {
            if (this.sheet.isLocked(row, column)) {
                return 'locked';
            }

            if (this.sheet.problem(row, column)) {
                return 'problem';
            }

            return this.sheet.isChanged(row, column) && row.id !== null ? 'changed' : '';
        },

        cellTitle(row: SheetRow, column: Column): string {
            if (this.sheet.isLocked(row, column)) {
                return 'This alias has talkgroups of a kind that this page can’t show, such as fully qualified P25 talkgroups. They are kept as they are.';
            }

            return this.sheet.problem(row, column) ?? row[column];
        },

        rowState(row: SheetRow): string {
            return row.error ? 'error' : row.deleted ? 'deleted' : row.id === null ? 'new' : '';
        },

        rowTitle(row: SheetRow): string {
            return row.error ?? (row.deleted ? 'Deleted when you save' : row.id === null ? 'Added when you save' : '');
        },

        /*
         * Selecting
         */

        select(cell: Cell, extend = false) {
            const row = Math.max(0, Math.min(this.sheet.view.length - 1, cell.row));
            const column = Math.max(0, Math.min(COLUMNS.length - 1, cell.column));

            this.focus = { row, column };

            if (!extend) {
                this.anchor = { row, column };
            }

            this.reveal(row);
        },

        reveal(index: number) {
            const grid = this.$refs.grid;
            // The column headings stay at the top, over the first row
            const top = index * ROW_HEIGHT;
            const bottom = top + ROW_HEIGHT * 2;

            if (grid && top < grid.scrollTop) {
                grid.scrollTop = top;
            } else if (grid && bottom > grid.scrollTop + grid.clientHeight) {
                grid.scrollTop = bottom - grid.clientHeight;
            }
        },

        pointerDown(event: MouseEvent, index: number, column: number) {
            if (this.isEditing(index, column)) {
                return;
            }

            this.commit();
            this.select({ row: index, column }, event.shiftKey);
            this.dragging = true;
            this.$refs.grid.focus({ preventScroll: true });
            event.preventDefault();
        },

        pointerOver(index: number, column: number) {
            if (this.dragging) {
                this.select({ row: index, column }, true);
            }
        },

        selectRows(index: number, extend: boolean) {
            this.commit();
            this.anchor = extend ? { row: this.anchor.row, column: 0 } : { row: index, column: 0 };
            this.focus = { row: index, column: COLUMNS.length - 1 };
            this.$refs.grid.focus({ preventScroll: true });
        },

        /*
         * Editing
         */

        startEditing(value?: string) {
            const row = this.sheet.view[this.focus.row];
            const column = COLUMNS[this.focus.column];

            if (!this.writable || !row || row.deleted || this.sheet.isLocked(row, column)) {
                return;
            }

            this.editing = { row: this.focus.row, column: this.focus.column, value: value ?? row[column] };
            this.$nextTick(() => {
                const input = this.$refs.input;
                input?.focus();

                if (value === undefined) {
                    input?.select();
                }
            });
        },

        commit() {
            if (this.editing) {
                const { row, column, value } = this.editing;
                this.editing = null;
                this.sheet.edit(row, COLUMNS[column], value);
            }
        },

        cancel() {
            this.editing = null;
            this.$refs.grid.focus({ preventScroll: true });
        },

        /** Keys while typing into a cell */
        editorKey(event: KeyboardEvent) {
            const moves: Record<string, Cell> = { Enter: { row: 1, column: 0 }, Tab: { row: 0, column: 1 } };
            const move = moves[event.key];

            if (event.key === 'Escape') {
                event.preventDefault();
                this.cancel();
            } else if (move) {
                event.preventDefault();
                this.commit();
                const step = event.shiftKey ? -1 : 1;
                this.select({ row: this.focus.row + move.row * step, column: this.focus.column + move.column * step });
                this.$refs.grid.focus({ preventScroll: true });
            }
        },

        /** Keys on the grid, as in a spreadsheet */
        gridKey(event: KeyboardEvent) {
            const command = event.metaKey || event.ctrlKey;

            // Keys typed quickly after the first one can arrive before the cell's input has the focus
            if (this.editing) {
                if (event.key.length === 1 && !command && !event.altKey) {
                    this.editing.value += event.key;
                    event.preventDefault();
                } else {
                    this.editorKey(event);
                }

                return;
            }

            const key = event.key.toLowerCase();

            if (command && key === 'z') {
                event.shiftKey ? this.redo() : this.undo();
            } else if (command && key === 'y') {
                this.redo();
            } else if (command && key === 'd') {
                this.fillDown();
            } else if (command && key === 'a') {
                this.anchor = { row: 0, column: 0 };
                this.focus = { row: this.sheet.view.length - 1, column: COLUMNS.length - 1 };
            } else if (command && key === 's') {
                void this.save();
            } else if (command) {
                // Copy, cut and paste arrive as clipboard events
                return;
            } else if (!this.move(event)) {
                if (event.key === 'Enter' || event.key === 'F2') {
                    this.startEditing();
                } else if (event.key === 'Delete' || event.key === 'Backspace') {
                    this.clear();
                } else if (event.key.length === 1 && !event.altKey) {
                    this.startEditing(event.key);
                } else {
                    return;
                }
            }

            event.preventDefault();
        },

        /** @returns whether the key moves the selection */
        move(event: KeyboardEvent): boolean {
            const rows = event.key === 'PageDown' ? PAGE_ROWS : event.key === 'PageUp' ? -PAGE_ROWS : 0;
            const moves: Record<string, Cell> = {
                ArrowUp: { row: -1, column: 0 },
                ArrowDown: { row: 1, column: 0 },
                ArrowLeft: { row: 0, column: -1 },
                ArrowRight: { row: 0, column: 1 },
                Tab: { row: 0, column: event.shiftKey ? -1 : 1 },
                PageUp: { row: rows, column: 0 },
                PageDown: { row: rows, column: 0 },
            };

            if (event.key === 'Home' || event.key === 'End') {
                this.select({ row: this.focus.row, column: event.key === 'Home' ? 0 : COLUMNS.length - 1 }, event.shiftKey);

                return true;
            }

            const move = moves[event.key];

            if (!move) {
                return false;
            }

            this.select({ row: this.focus.row + move.row, column: this.focus.column + move.column }, event.shiftKey && event.key !== 'Tab');

            return true;
        },

        copy(event: ClipboardEvent) {
            if (this.editing) {
                return;
            }

            event.clipboardData?.setData('text/plain', this.sheet.copy(this.range()));
            event.preventDefault();
        },

        cut(event: ClipboardEvent) {
            if (!this.editing && this.writable) {
                this.copy(event);
                this.clear();
            }
        },

        paste(event: ClipboardEvent) {
            if (this.editing || !this.writable) {
                return;
            }

            const text = event.clipboardData?.getData('text/plain') ?? '';
            event.preventDefault();

            // A table copied from RadioReference is imported rather than pasted as it is
            if (parseRadioReference(text).length > 0) {
                this.openImport(text);

                return;
            }

            const pasted = this.sheet.paste(text, this.range());
            this.anchor = { row: pasted.top, column: pasted.left };
            this.focus = { row: pasted.bottom, column: pasted.right };
        },

        /*
         * Importing a RadioReference talkgroup table
         */

        openImport(text = '') {
            this.commit();
            this.importText = text;
            this.importOptions = { ...this.importOptions, list: this.importOptions.list || this.mainList() };
            this.$flux.modal(IMPORT_MODAL).show();
        },

        /** The alias list that most aliases are in */
        mainList(): string {
            const counts = new Map<string, number>();
            this.sheet.rows.forEach((row) => counts.set(row.list, (counts.get(row.list) ?? 0) + 1));

            return [...counts.entries()].sort((a, b) => b[1] - a[1])[0]?.[0] ?? '';
        },

        lists(): string[] {
            return [...new Set(this.sheet.rows.map((row) => row.list).filter((list) => list !== ''))].sort();
        },

        importTalkgroups(): Talkgroup[] {
            return parseRadioReference(this.importText);
        },

        importPlan(): PlannedRow[] {
            return plan(this.importTalkgroups(), this.sheet.rows, this.importOptions);
        },

        importSummary(): string {
            const planned = this.importPlan();
            const count = (actions: Action[]): number => planned.filter((row) => actions.includes(row.action)).length;
            const parts = [`${count(['add'])} to add`, `${count(['update'])} to update`, `${count(['duplicate', 'unchanged', 'encrypted', 'invalid'])} skipped`];

            return planned.length === 0 ? '' : parts.join(', ');
        },

        canImport(): boolean {
            return this.importOptions.list.trim() !== '' && this.importPlan().some((row) => row.action === 'add' || row.action === 'update');
        },

        applyImport() {
            if (!this.canImport()) {
                return;
            }

            const planned = this.importPlan();
            const added = newRows(planned, this.importOptions);
            const updates = planned
                .filter((row) => row.action === 'update' && row.existing !== null)
                .map((row) => ({ key: row.existing as string, values: { name: row.name, group: row.group } }));
            const before = this.sheet.rows.length;

            this.sheet.importRows(added, updates);
            this.$flux.modal(IMPORT_MODAL).close();
            this.message = `Imported ${added.length + updates.length} talkgroups. Check them, then save.`;

            if (added.length > 0) {
                this.select({ row: this.sheet.view.indexOf(this.sheet.rows[before]), column: COLUMNS.indexOf('name') });
            }

            this.$refs.grid.focus({ preventScroll: true });
        },

        clear() {
            if (this.writable) {
                this.sheet.clear(this.range());
            }
        },

        fillDown() {
            if (this.writable) {
                this.sheet.fillDown(this.range());
            }
        },

        undo() {
            this.commit();
            this.sheet.undo();
        },

        redo() {
            this.commit();
            this.sheet.redo();
        },

        addRow() {
            this.commit();
            const index = this.sheet.addRow(this.sheet.view.length > 0 ? this.range().bottom : null);
            this.select({ row: index, column: COLUMNS.indexOf('name') });
            this.$refs.grid.focus({ preventScroll: true });
        },

        toggleDeleted() {
            this.commit();
            this.sheet.toggleDeleted(this.range());
        },

        selectedRows(): number {
            const range = this.range();

            return this.sheet.view.length === 0 ? 0 : range.bottom - range.top + 1;
        },

        deleteLabel(): string {
            const range = this.range();
            const rows = this.sheet.view.slice(range.top, range.bottom + 1);
            const count = rows.length;

            if (rows.length > 0 && rows.every((row) => row.deleted)) {
                return count === 1 ? 'Keep row' : `Keep ${count} rows`;
            }

            return count === 1 ? 'Delete row' : `Delete ${count} rows`;
        },
    };
}
