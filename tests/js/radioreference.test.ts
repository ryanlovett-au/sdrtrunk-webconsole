import { describe, expect, it } from 'vite-plus/test';
import { DEFAULT_OPTIONS, newRows, parseMode, parseRadioReference, plan } from '../../resources/js/talkgroups/radioreference';
import { Sheet } from '../../resources/js/talkgroups/sheet';
import type { Row } from '../../resources/js/talkgroups/values';

// Made-up talkgroups, laid out as RadioReference's pages are
const WITH_HEADER = [
    'Fire Dispatch Copy',
    'DEC\tHEX\tMode\tAlpha Tag\tDescription\tTag',
    '1001\t3e9\tD\tFD Main\tFire Main Dispatch\tFire Dispatch',
    '1002\t3ea\tT\tFD Ops 1\t\tFire-Tac',
    '',
    'Law Enforcement',
    'DEC\tHEX\tMode\tAlpha Tag\tDescription\tTag',
    '2001\t7d1\tD ENC\tPD Main\tPolice Main\tLaw Dispatch',
    '2002\t7d2\tTe\tPD Tac\tPolice Tactical\tLaw Tac',
    '1001\t3e9\tD\tFD Main\tAgain\tFire Dispatch',
].join('\n');

const row = (id: number, name: string, extra: Partial<Row> = {}): Row & { key: string } => ({
    id,
    key: `alias-${id}`,
    list: 'County',
    group: 'Old',
    name,
    protocol: 'APCO-25',
    talkgroup: '1001',
    color: '',
    icon: '',
    listen: 'Default',
    record: 'No',
    stream: '',
    locked: [],
    ...extra,
});

describe('RadioReference tables', () => {
    it('reads tables with headers, and their category headings', () => {
        const talkgroups = parseRadioReference(WITH_HEADER);

        expect(talkgroups.map(({ talkgroup, mode, category }) => [talkgroup, mode, category])).toEqual([
            [1001, 'D', 'Fire Dispatch'],
            [1002, 'T', 'Fire Dispatch'],
            [2001, 'DE', 'Law Enforcement'],
            [2002, 'Te', 'Law Enforcement'],
            [1001, 'D', 'Law Enforcement'],
        ]);
        expect(talkgroups[0]).toMatchObject({ line: 3, alphaTag: 'FD Main', description: 'Fire Main Dispatch', tag: 'Fire Dispatch' });
    });

    it('reads rows without a header by their decimal, hex and mode', () => {
        expect(parseRadioReference('x\t3001\tbb9\tA\tTag\tDesc\tWorks').map(({ talkgroup, description, tag }) => [talkgroup, description, tag])).toEqual([
            [3001, 'Desc', 'Works'],
        ]);
        expect(parseRadioReference('Name\tNumber\nFire\t1001')).toEqual([]);
        expect(parseRadioReference('1001\t3ea\tD\tWrong hex')).toEqual([]);
    });

    it('reads every way of writing a mode', () => {
        expect(['D', 'DE', 'De', 'E', 'TDE', 'TDe', 'T enc', 'D ENC', 'M', 'X', 'D E'].map(parseMode)).toEqual([
            'D',
            'DE',
            'De',
            'DE',
            'TE',
            'Te',
            'Te',
            'DE',
            'M',
            null,
            null,
        ]);
    });
});

describe('importing', () => {
    const talkgroups = parseRadioReference(WITH_HEADER);

    it('adds new talkgroups and skips what is there already', () => {
        const planned = plan(talkgroups, [row(1, 'Fire Main')], { ...DEFAULT_OPTIONS, list: 'county' });

        expect(planned.map(({ action, name, group }) => [action, name, group])).toEqual([
            ['duplicate', 'Fire Main Dispatch', 'Fire Dispatch'],
            ['add', 'FD Ops 1', 'Fire-Tac'],
            ['add', 'Police Main', 'Law Dispatch'],
            ['add', 'Police Tactical', 'Law Tac'],
            ['duplicate', 'Again', 'Fire Dispatch'],
        ]);
        expect(planned[0].note).toBe('“Fire Main” has this talkgroup');
        expect(planned[4].note).toBe('Also on line 3');
    });

    it('updates existing aliases, names from alpha tags and handles encrypted talkgroups', () => {
        const options = { ...DEFAULT_OPTIONS, list: 'County', existing: 'update', name: 'alphaTag', group: 'category', encrypted: 'doNotMonitor' } as const;
        const planned = plan(talkgroups, [row(1, 'Fire Main')], options);

        expect(planned.map(({ action, name, group, existing }) => [action, name, group, existing])).toEqual([
            ['update', 'FD Main', 'Fire Dispatch', 'alias-1'],
            ['add', 'FD Ops 1', 'Fire Dispatch', null],
            ['add', 'PD Main', 'Law Enforcement', null],
            ['add', 'PD Tac', 'Law Enforcement', null],
            ['duplicate', 'FD Main', 'Law Enforcement', 'alias-1'],
        ]);
        // Only full time encryption (E) is not monitored
        expect(newRows(planned, options).map(({ name, listen }) => [name, listen])).toEqual([
            ['FD Ops 1', undefined],
            ['PD Main', 'Do not monitor'],
            ['PD Tac', undefined],
        ]);

        expect(plan(talkgroups, [], { ...options, encrypted: 'skip' }).map(({ action }) => action)).toEqual(['add', 'add', 'encrypted', 'add', 'duplicate']);
        expect(plan(parseRadioReference('70000\t11170\tD\tBig\tBig\tX'), [], options)[0]).toMatchObject({ action: 'invalid', note: 'Too large for APCO-25' });
    });

    it('goes into the sheet as one step', () => {
        const sheet = new Sheet([row(1, 'Fire Main')]);
        const options = { ...DEFAULT_OPTIONS, list: 'County', existing: 'update' } as const;
        const planned = plan(talkgroups, sheet.rows, options);

        sheet.importRows(
            newRows(planned, options),
            planned.filter(({ action }) => action === 'update').map(({ existing, name, group }) => ({ key: existing ?? '', values: { name, group } })),
        );

        expect(sheet.view.map(({ name, talkgroup, protocol }) => [name, talkgroup, protocol])).toEqual([
            ['Fire Main Dispatch', '1001', 'APCO-25'],
            ['FD Ops 1', '1002', 'APCO-25'],
            ['Police Main', '2001', 'APCO-25'],
            ['Police Tactical', '2002', 'APCO-25'],
        ]);

        sheet.undo();
        expect(sheet.view.map(({ name }) => name)).toEqual(['Fire Main']);
    });
});
