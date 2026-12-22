import type { Layout, Talkgroup } from './types';

export interface DraftGroup {
    id: string;
    name: string;
    cards: Talkgroup[];
}

export interface DraftColumn {
    id: string;
    /** How many cards fit next to each other. Decides how wide the column is compared to the others. */
    width: number;
    groups: DraftGroup[];
}

/** What is sent to be saved: the width of each column, and the groups with the number of their column. */
export interface LayoutDocument {
    name: string;
    columns: number[];
    groups: { id: string; name: string; column: number; cards: string[] }[];
}

export const MAX_WIDTH = 6;

/** Where a group is dropped to get a column of its own */
export const NEW_COLUMN = 'new';

/**
 * A layout while it is being edited: columns of groups of talkgroups. A talkgroup is in one group, or in none and then
 * listed as unused.
 *
 * Has no knowledge of the page. The page makes it reactive, and calls these methods for clicks, keys and drags alike.
 */
export class LayoutEditor {
    /** The layout that is changed, or null for a new one */
    id: string | null;
    name: string;
    columns: DraftColumn[];
    /** Ids of the talkgroups that the next move applies to */
    selected: string[] = [];
    search = '';

    private readonly catalogue: Talkgroup[];
    private readonly saved: string;

    /**
     * @param name for a layout that has none yet
     * @param room how many cards fit next to each other on this screen, to make columns for a layout without them
     */
    constructor(layout: Layout, catalogue: Talkgroup[], name: string, room: number) {
        this.id = layout.id;
        this.name = layout.name ?? name;
        this.catalogue = catalogue;

        const groups = layout.groups.map(({ id, name, column, cards }) => ({ column, group: { id, name, cards: cards.map(({ talkgroup }) => talkgroup) } }));
        this.columns = layout.columns
            ? layout.columns.map((width, index) => newColumn(width, groups.filter(({ column }) => column === index).map(({ group }) => group)))
            : spread(
                  groups.map(({ group }) => group),
                  room,
              );
        this.saved = JSON.stringify(this.document());
    }

    get groups(): DraftGroup[] {
        return this.columns.flatMap((column) => column.groups);
    }

    /** Empty columns are left out. */
    document(): LayoutDocument {
        const columns = this.columns.filter((column) => column.groups.length > 0);

        return {
            name: this.name.trim(),
            columns: columns.map(({ width }) => width),
            groups: columns.flatMap(({ groups }, column) => groups.map(({ id, name, cards }) => ({ id, name: name.trim(), column, cards: cards.map((card) => card.id) }))),
        };
    }

    isChanged(): boolean {
        return JSON.stringify(this.document()) !== this.saved;
    }

    /** Everything that has to be named has a name. */
    isValid(): boolean {
        return this.name.trim() !== '' && this.groups.every((group) => group.name.trim() !== '');
    }

    addColumn(): DraftColumn {
        this.columns.push(newColumn(1));

        return this.columns[this.columns.length - 1];
    }

    /** Only for a column without groups. */
    removeColumn(id: string): void {
        this.columns = this.columns.filter((column) => column.id !== id || column.groups.length > 0);
    }

    widen(column: DraftColumn, by: 1 | -1): void {
        column.width = Math.max(1, Math.min(MAX_WIDTH, column.width + by));
    }

    addGroup(column: DraftColumn): DraftGroup {
        column.groups.push({ id: crypto.randomUUID(), name: '', cards: [] });

        return column.groups[column.groups.length - 1];
    }

    /** Its talkgroups become unused. */
    removeGroup(id: string): void {
        for (const column of this.columns) {
            column.groups = column.groups.filter((group) => group.id !== id);
        }
    }

    /** Puts a group in a column in front of another group, or last. */
    moveGroup(id: string, columnId: string, before: string | null = null): void {
        const group = this.groups.find((candidate) => candidate.id === id);
        const target = columnId === NEW_COLUMN ? this.addColumn() : this.columns.find((column) => column.id === columnId);

        if (group && target) {
            const place = before === id ? this.nextGroup(id) : before;
            this.removeGroup(id);
            target.groups.splice(indexOrEnd(target.groups, place), 0, group);
        }
    }

    /** Moves a group one place, for those who don't drag. Past the last column it gets a new one. */
    nudgeGroup(id: string, key: string): void {
        const x = this.columns.findIndex((column) => column.groups.some((group) => group.id === id));
        const { groups } = this.columns[x];
        const y = groups.findIndex((group) => group.id === id);

        if (key === 'ArrowUp' && y > 0) {
            this.moveGroup(id, this.columns[x].id, groups[y - 1].id);
        } else if (key === 'ArrowDown' && y < groups.length - 1) {
            this.moveGroup(id, this.columns[x].id, groups[y + 2]?.id ?? null);
        } else if (key === 'ArrowLeft' && x > 0) {
            this.moveGroup(id, this.columns[x - 1].id, this.columns[x - 1].groups[y]?.id ?? null);
        } else if (key === 'ArrowRight' && (x < this.columns.length - 1 || groups.length > 1)) {
            this.moveGroup(id, this.columns[x + 1]?.id ?? NEW_COLUMN, this.columns[x + 1]?.groups[y]?.id ?? null);
        }
    }

    /** Puts talkgroups in a group in front of one of its cards, or last. */
    place(ids: string[], groupId: string, before: string | null = null): void {
        const target = this.groups.find((group) => group.id === groupId);

        if (!target) {
            return;
        }

        const moving = this.find(ids);
        // The card to put them in front of may be moving itself
        const next = target.cards.slice(target.cards.findIndex((card) => card.id === before)).find((card) => !ids.includes(card.id));
        this.unplace(ids);
        target.cards.splice(indexOrEnd(target.cards, before === null ? null : (next?.id ?? null)), 0, ...moving);
        this.selected = [];
    }

    /** Takes talkgroups off the layout. */
    remove(ids: string[]): void {
        this.unplace(ids);
        this.selected = [];
    }

    toggle(id: string): void {
        this.selected = this.isSelected(id) ? this.selected.filter((other) => other !== id) : [...this.selected, id];
    }

    isSelected(id: string): boolean {
        return this.selected.includes(id);
    }

    /** What dragging a talkgroup moves: every selected one, if it is among them. */
    dragged(id: string): string[] {
        return this.isSelected(id) ? this.selected : [id];
    }

    selectedOnLayout(): boolean {
        return this.groups.some((group) => group.cards.some((card) => this.isSelected(card.id)));
    }

    /** Those of a radio system that another sdrtrunk of it shares, and that are on the layout, are left out. */
    unused(): Talkgroup[] {
        const placed = new Set(this.groups.flatMap((group) => group.cards.map(shared)));

        return this.catalogue.filter((talkgroup) => !placed.has(shared(talkgroup)));
    }

    /** Whether the talkgroups are from more than one radio system, which they are then labelled with. */
    severalSystems(): boolean {
        return new Set(this.catalogue.map((talkgroup) => talkgroup.system)).size > 1;
    }

    /** The second line of a tile */
    details(talkgroup: Talkgroup): string {
        const numbers = talkgroup.available ? talkgroup.numbers : 'not in sdrtrunk';

        return this.severalSystems() && talkgroup.system ? `${numbers} · ${talkgroup.system}` : numbers;
    }

    /** The unused talkgroups that match the search. */
    found(): Talkgroup[] {
        const words = this.search.toLowerCase().split(/\s+/).filter(Boolean);

        return this.unused().filter((talkgroup) => {
            const text = `${talkgroup.name} ${talkgroup.numbers} ${talkgroup.group ?? ''} ${talkgroup.system ?? ''}`.toLowerCase();

            return words.every((word) => text.includes(word));
        });
    }

    selectFound(): void {
        this.selected = [...new Set([...this.selected, ...this.found().map((talkgroup) => talkgroup.id)])];
    }

    private nextGroup(id: string): string | null {
        const groups = this.columns.find((column) => column.groups.some((group) => group.id === id))?.groups ?? [];

        return groups[groups.findIndex((group) => group.id === id) + 1]?.id ?? null;
    }

    /** In the order they are shown: those on the layout first. */
    private find(ids: string[]): Talkgroup[] {
        const wanted = new Set(ids);

        return [...this.groups.flatMap((group) => group.cards), ...this.unused()].filter((talkgroup) => wanted.has(talkgroup.id));
    }

    private unplace(ids: string[]): void {
        const moving = new Set(ids);

        for (const group of this.groups) {
            if (group.cards.some((card) => moving.has(card.id))) {
                group.cards = group.cards.filter((card) => !moving.has(card.id));
            }
        }
    }
}

/** Divides groups over columns that fill the screen, with more room for those with many cards. */
export function spread(groups: DraftGroup[], room: number): DraftColumn[] {
    const count = Math.max(1, Math.min(groups.length, room));
    const columns = Array.from({ length: count }, () => newColumn(1));
    const cards = (column: DraftColumn) => column.groups.reduce((sum, group) => sum + group.cards.length + 1, 0);

    groups.forEach((group, index) => {
        const shortest = columns.reduce((best, column) => (cards(column) < cards(best) ? column : best));
        (index < count ? columns[index] : shortest).groups.push(group);
    });

    for (let spare = room - count; spare > 0; spare--) {
        const longest = columns.reduce((best, column) => (cards(column) / column.width > cards(best) / best.width ? column : best));

        if (longest.width === MAX_WIDTH || cards(longest) / longest.width < 8) {
            break;
        }
        longest.width++;
    }

    return columns;
}

function newColumn(width: number, groups: DraftGroup[] = []): DraftColumn {
    return { id: crypto.randomUUID(), width, groups };
}

function indexOrEnd(items: { id: string }[], id: string | null): number {
    const index = items.findIndex((item) => item.id === id);

    return index < 0 ? items.length : index;
}

/** What a talkgroup is the same as */
function shared(talkgroup: Talkgroup): string {
    return talkgroup.key ?? talkgroup.id;
}
