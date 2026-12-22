import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LayoutEditor, NEW_COLUMN, spread } from '../../resources/js/console/editor';
import type { Talkgroup } from '../../resources/js/console/types';

const talkgroup = (id: string, group: string | null = null): Talkgroup => ({ id, name: `Name ${id}`, numbers: `10${id}`, color: null, available: true, group });

describe('LayoutEditor', () => {
    let editor: LayoutEditor;
    const cards = () => editor.groups.map((group) => `${group.id}:${group.cards.map((card) => card.id).join('')}`);

    beforeEach(() => {
        const [a, b, c, d, e, f] = ['a', 'b', 'c', 'd', 'e', 'f'].map((id) => talkgroup(id, id === 'f' ? 'Police' : 'Fire'));
        editor = new LayoutEditor(
            {
                id: null,
                name: null,
                columns: [2, 1],
                settings: null,
                saved: [],
                groups: [
                    { id: '1', name: 'One', column: 0, cards: [a, b, c].map((entry) => ({ talkgroup: entry })) },
                    { id: '2', name: 'Two', column: 1, cards: [{ talkgroup: d }] },
                ],
            },
            [a, b, c, d, e, f],
            'My layout',
            4,
        );
    });

    it('moves cards within and between groups', () => {
        editor.place(['c'], '1', 'a');
        expect(cards()).toEqual(['1:cab', '2:d']);
        editor.place(['a'], '2');
        expect(cards()).toEqual(['1:cb', '2:da']);
        editor.place(['a'], '2', 'd');
        expect(cards()).toEqual(['1:cb', '2:ad']);
        editor.place(['a'], '2', 'a');
        expect(cards()).toEqual(['1:cb', '2:ad']);
        editor.place(['a'], 'gone');
        expect(cards()).toEqual(['1:cb', '2:ad']);
    });

    it('moves the whole selection when one of it is dragged', () => {
        editor.toggle('b');
        editor.toggle('e');
        editor.toggle('a');
        expect(editor.dragged('c')).toEqual(['c']);

        editor.place(editor.dragged('b'), '2', 'd');
        expect(cards()).toEqual(['1:c', '2:abed']);
        expect(editor.selected).toEqual([]);

        // In front of a card that moves too: they end up in front of the one after it
        editor.place(['a', 'b'], '2', 'b');
        expect(cards()).toEqual(['1:c', '2:abed']);
    });

    it('lists what is not on the layout, and finds it by name, number or group', () => {
        expect(editor.found().map(({ id }) => id)).toEqual(['e', 'f']);
        editor.search = 'police';
        expect(editor.found().map(({ id }) => id)).toEqual(['f']);
        editor.search = 'NAME 10e';
        expect(editor.found().map(({ id }) => id)).toEqual(['e']);
        editor.selectFound();
        editor.search = '';
        expect(editor.selected).toEqual(['e']);
        expect(editor.selectedOnLayout()).toBe(false);

        editor.remove(['a']);
        editor.removeGroup('2');
        expect(editor.unused().map(({ id }) => id)).toEqual(['a', 'd', 'e', 'f']);
    });

    it('moves groups into and within columns', () => {
        const columns = () => editor.columns.map((column) => `${column.width}:${column.groups.map(({ id }) => id).join('')}`);
        const [first, second] = editor.columns;

        editor.moveGroup('2', first.id, '1');
        expect(columns()).toEqual(['2:21', '1:']);
        editor.moveGroup('2', first.id, '2');
        expect(columns()).toEqual(['2:21', '1:']);
        editor.moveGroup('2', first.id);
        expect(columns()).toEqual(['2:12', '1:']);
        editor.moveGroup('1', NEW_COLUMN);
        expect(columns()).toEqual(['2:2', '1:', '1:1']);

        editor.widen(editor.columns[0], 1);
        editor.widen(editor.columns[1], 1);
        editor.removeColumn(first.id);
        editor.removeColumn(second.id);
        expect(columns()).toEqual(['3:2', '1:1']);
    });

    it('moves a group with the arrow keys', () => {
        const columns = () => editor.columns.map((column) => column.groups.map(({ id }) => id).join(''));
        const press = (keys: string) => [...keys].forEach((key) => editor.nudgeGroup('1', { l: 'ArrowLeft', r: 'ArrowRight', u: 'ArrowUp', d: 'ArrowDown' }[key]!));

        press('u');
        press('l');
        expect(columns()).toEqual(['1', '2']);
        press('r');
        expect(columns()).toEqual(['', '12']);
        press('d');
        expect(columns()).toEqual(['', '21']);
        press('u');
        expect(columns()).toEqual(['', '12']);
        press('r');
        expect(columns()).toEqual(['', '2', '1']);
        press('r');
        expect(columns()).toEqual(['', '2', '1']);
    });

    it('adds a group, and leaves out empty columns when saving', () => {
        const added = editor.addGroup(editor.addColumn());
        added.name = 'New';
        editor.addColumn();
        editor.removeGroup('1');

        expect(editor.document()).toMatchObject({ columns: [1, 1], groups: [{ name: 'Two', column: 0 }, { name: 'New', column: 1 }] });
    });

    it('makes columns for a layout without them', () => {
        const group = (id: string, count: number) => ({ id, name: id, cards: Array.from({ length: count }, (_, i) => talkgroup(`${id}${i}`)) });
        const shape = (sizes: number[], room: number) =>
            spread(
                sizes.map((size, i) => group(String(i), size)),
                room,
            ).map((column) => `${column.width}:${column.groups.map(({ id }) => id).join('')}`);

        expect(shape([21, 183, 32, 65], 6)).toEqual(['1:0', '3:1', '1:2', '1:3']);
        expect(shape([5, 3, 2, 1], 2)).toEqual(['1:03', '1:12']);
        expect(shape([2], 6)).toEqual(['1:0']);
        expect(shape([], 6)).toEqual(['1:']);
    });

    it('knows when there is something to save, and whether it can be', () => {
        expect(editor.isChanged()).toBe(false);
        editor.toggle('a');
        expect(editor.isChanged()).toBe(false);
        editor.groups[0].name = ' ';
        expect([editor.isChanged(), editor.isValid()]).toEqual([true, false]);
        editor.groups[0].name = 'One';
        expect([editor.isChanged(), editor.isValid()]).toEqual([false, true]);
        editor.place(['a'], '2');
        expect(editor.document().groups[1]).toEqual({ id: '2', name: 'Two', column: 1, cards: ['d', 'a'] });
    });
});

describe('LayoutEditor with several sdrtrunks', () => {
    const at = (id: string, system: string, key: string): Talkgroup => ({ id, name: `Name ${id}`, numbers: '101', color: null, available: true, system, key });

    it('treats a talkgroup that the sites of a radio system share as one', () => {
        const north = at('north', 'GRN', 'grn-101');
        const editor = new LayoutEditor(
            { id: null, name: null, columns: [1], settings: null, saved: [], groups: [{ id: '1', name: 'One', column: 0, cards: [{ talkgroup: north }] }] },
            // The list has one of them, which need not be the one on the layout
            [at('south', 'GRN', 'grn-101'), at('city', 'City', 'city-101')],
            'My layout',
            4,
        );

        expect(editor.unused().map(({ id }) => id)).toEqual(['city']);
        expect(editor.severalSystems()).toBe(true);
        expect(editor.details(north)).toBe('101 · GRN');

        editor.search = 'city';
        expect(editor.found().map(({ id }) => id)).toEqual(['city']);
    });
});
