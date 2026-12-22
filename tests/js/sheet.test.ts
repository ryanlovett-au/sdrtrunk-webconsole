import { describe, expect, it } from 'vite-plus/test';
import { parseTable, Sheet } from '../../resources/js/talkgroups/sheet';
import { parseListen, parseTalkgroups, problem, type Row, tidy } from '../../resources/js/talkgroups/values';

const row = (id: number, name: string, extra: Partial<Row> = {}): Row => ({
    id,
    list: 'Demo',
    group: 'Fire',
    name,
    protocol: 'APCO-25',
    talkgroup: String(100 + id),
    color: '',
    icon: '',
    listen: 'Default',
    record: 'No',
    stream: '',
    locked: [],
    ...extra,
});

const all = (sheet: Sheet, column: keyof Row = 'name'): unknown[] => sheet.view.map((candidate) => candidate[column]);

describe('values', () => {
    it('reads values the way the desktop alias sheet does', () => {
        expect([tidy('protocol', 'p25'), tidy('listen', 'mute'), tidy('listen', 'p5'), tidy('record', 'x'), tidy('color', 'FF8800')]).toEqual([
            'APCO-25',
            'Do not monitor',
            'Priority 5',
            'Yes',
            '#ff8800',
        ]);
        expect(tidy('talkgroup', '101 ;200 – 299')).toBe('101, 200-299');
        expect(tidy('stream', 'A; B;A')).toBe('A; B');
    });

    it('explains what is wrong', () => {
        expect(problem(row(1, ''), 'name')).not.toBeNull();
        expect(problem(row(1, 'A', { talkgroup: '300-200' }), 'talkgroup')).not.toBeNull();
        expect(problem(row(1, 'A', { protocol: '' }), 'talkgroup')).toBe('Choose the protocol of the talkgroup.');
        expect(problem(row(1, 'A', { talkgroup: 'x', locked: ['protocol', 'talkgroup'] }), 'talkgroup')).toBeNull();
        expect(problem(row(1, 'A', { listen: 'Priority 101' }), 'listen')).not.toBeNull();
        expect([parseListen('Priority 100'), parseListen('-1'), parseTalkgroups('')]).toEqual([100, -1, []]);
    });
});

describe('the sheet', () => {
    it('sorts by alias list, group and name, and filters on any column', () => {
        const sheet = new Sheet([row(1, 'B'), row(2, 'A'), row(3, 'C', { group: 'Ambulance' })]);
        expect(all(sheet)).toEqual(['C', 'A', 'B']);

        sheet.setFilter('ambul');
        expect(all(sheet)).toEqual(['C']);
    });

    it('sends only what changed, and undoes and redoes', () => {
        const sheet = new Sheet([row(1, 'A'), row(2, 'B')]);

        sheet.edit(0, 'name', 'Alpha');
        sheet.edit(1, 'listen', 'off');
        expect(sheet.changes()).toEqual([
            { key: 'alias-1', id: 1, values: { name: 'Alpha' }, delete: false },
            { key: 'alias-2', id: 2, values: { listen: 'Do not monitor' }, delete: false },
        ]);

        sheet.undo();
        sheet.undo();
        expect(sheet.changes()).toEqual([]);
        sheet.redo();
        expect(all(sheet)).toEqual(['Alpha', 'B']);
        expect(sheet.canRedo).toBe(true);

        sheet.edit(1, 'name', 'Bravo');
        expect(sheet.canRedo).toBe(false);
    });

    it('copies and pastes as a spreadsheet does, adding rows for the rest', () => {
        const sheet = new Sheet([row(1, 'A')]);

        expect(sheet.copy({ top: 0, left: 1, bottom: 0, right: 2 })).toBe('Fire\tA');

        const pasted = sheet.paste('Police\tP1\r\nPolice\t"P2 ""north"""\n', { top: 0, left: 1, bottom: 0, right: 1 });
        expect(pasted).toEqual({ top: 0, left: 1, bottom: 1, right: 2 });
        expect(all(sheet)).toEqual(['P1', 'P2 "north"']);
        expect(sheet.changes()[1]).toMatchObject({ id: null, values: { list: 'Demo', group: 'Police', name: 'P2 "north"', protocol: 'APCO-25' } });

        sheet.undo();
        expect(all(sheet)).toEqual(['A']);
    });

    it('fills one pasted value into the whole selection, and fills down', () => {
        const sheet = new Sheet([row(1, 'A'), row(2, 'B'), row(3, 'C')]);

        sheet.paste('Yes', { top: 0, left: 8, bottom: 1, right: 8 });
        expect(all(sheet, 'record')).toEqual(['Yes', 'Yes', 'No']);

        sheet.fillDown({ top: 0, left: 8, bottom: 2, right: 8 });
        expect(all(sheet, 'record')).toEqual(['Yes', 'Yes', 'Yes']);
    });

    it('leaves locked cells and deleted rows alone', () => {
        const sheet = new Sheet([row(1, 'A', { locked: ['protocol', 'talkgroup'] }), row(2, 'B')]);

        sheet.toggleDeleted({ top: 1, left: 0, bottom: 1, right: 0 });
        sheet.clear({ top: 0, left: 3, bottom: 1, right: 4 });
        expect(all(sheet, 'talkgroup')).toEqual(['101', '102']);
        expect(sheet.changes()).toEqual([{ key: 'alias-2', id: 2, values: {}, delete: true }]);
    });

    it('adds rows like the one above, and drops new rows that are deleted', () => {
        const sheet = new Sheet([row(1, 'A'), row(2, 'B')]);

        expect(sheet.addRow(0)).toBe(1);
        expect(sheet.view[1]).toMatchObject({ id: null, list: 'Demo', group: 'Fire', protocol: 'APCO-25', name: '' });
        expect(sheet.problems()).toBe(1);

        sheet.toggleDeleted({ top: 1, left: 0, bottom: 1, right: 0 });
        expect([sheet.changes(), sheet.problems()]).toEqual([[], 0]);
    });

    it('takes in what saving did', () => {
        const sheet = new Sheet([row(1, 'A'), row(2, 'B'), row(3, 'C')]);
        sheet.edit(0, 'name', 'Alpha');
        sheet.edit(1, 'name', 'Bravo');
        sheet.toggleDeleted({ top: 2, left: 0, bottom: 2, right: 0 });
        const added = sheet.addRow(null);
        sheet.edit(added, 'name', 'Delta');

        sheet.saved([
            { key: 'alias-1', row: row(1, 'Alpha'), error: null },
            { key: 'alias-2', row: null, error: 'It was changed in sdrtrunk in the meantime.' },
            { key: 'alias-3', row: null, error: null },
            { key: sheet.view[added].key, row: row(4, 'Delta'), error: null },
        ]);

        expect(all(sheet)).toEqual(['Alpha', 'Bravo', 'Delta']);
        expect(sheet.view.map((candidate) => [candidate.id, candidate.error])).toEqual([
            [1, null],
            [2, 'It was changed in sdrtrunk in the meantime.'],
            [4, null],
        ]);
        expect(sheet.changes()).toEqual([{ key: 'alias-2', id: 2, values: { name: 'Bravo' }, delete: false }]);
        expect(sheet.canUndo).toBe(false);
    });

    it('reads tab separated text with quotes', () => {
        expect(parseTable('a\t"b\tc"\n"d\ne"\tf\n')).toEqual([
            ['a', 'b\tc'],
            ['d\ne', 'f'],
        ]);
        expect(parseTable('')).toEqual([]);
    });
});
