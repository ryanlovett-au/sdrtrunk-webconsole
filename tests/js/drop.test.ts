import { describe, expect, it } from 'vite-plus/test';
import { type Box, type DropColumn, dropTarget } from '../../resources/js/console/drop';

const box = (left: number, top: number, right: number, bottom: number): Box => ({ left, top, right, bottom });

/*
 * A wide column and a narrow one in the first row, two narrow ones in the second, as in:
 *
 *   | Dispatch (0-1000)        | Fire (1010-1250) |
 *   | Police (0-400) | Ambulance (410-810) |
 */
const columns: DropColumn[] = [
    { id: 'wide', box: box(0, 0, 1000, 500), list: box(10, 40, 990, 450), groups: [{ id: 'dispatch', box: box(10, 40, 990, 450) }] },
    { id: 'narrow', box: box(1010, 0, 1250, 300), list: box(1020, 40, 1240, 250), groups: [{ id: 'fire', box: box(1020, 40, 1240, 250) }] },
    { id: 'police', box: box(0, 520, 400, 900), list: box(10, 560, 390, 850), groups: [] },
    { id: 'ambulance', box: box(410, 520, 810, 900), list: box(420, 560, 800, 850), groups: [{ id: 'ambulance-group', box: box(420, 560, 800, 850) }] },
];

describe('dropping a group', () => {
    it('goes under the last group when below its middle', () => {
        expect(dropTarget(1100, 200, columns)).toEqual({ column: 'narrow', before: null, line: { left: 1020, top: 252, width: 220 } });
    });

    it('goes in front of a group when above its middle', () => {
        expect(dropTarget(1100, 100, columns)).toMatchObject({ column: 'narrow', before: 'fire', line: { top: 34 } });
    });

    it('counts the empty space under a short column as that column', () => {
        expect(dropTarget(1100, 450, columns)).toMatchObject({ column: 'narrow', before: null });
    });

    it('goes at the top of an empty column', () => {
        expect(dropTarget(200, 700, columns)).toEqual({ column: 'police', before: null, line: { left: 10, top: 562, width: 380 } });
    });

    it('goes to the nearest column when away from all of them', () => {
        expect(dropTarget(1500, 100, columns)).toMatchObject({ column: 'narrow' });
        expect(dropTarget(1000, 950, columns)).toMatchObject({ column: 'ambulance', before: null });
    });

    it('has nowhere to go without columns', () => {
        expect(dropTarget(0, 0, [])).toBeNull();
    });
});
