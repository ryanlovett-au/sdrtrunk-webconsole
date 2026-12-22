import { describe, expect, it } from 'vite-plus/test';
import { contrast, ink, type Look, paint, parse } from '../../resources/js/console/colors';

const COLORS = [null, '#000000', '#ffffff', '#cc2200', '#0066cc', '#229944', '#101010', '#ffff00', '#000080', '#ff00ff', '#808080'];
const STATES: Look[] = ['idle', 'active', 'muted', 'encrypted', 'clear', 'hang', 'hang-encrypted', 'hang-clear'];

describe('card colours', () => {
    it.each([false, true])('are readable in every state (dark: %s)', (dark) => {
        for (const state of STATES) {
            const { fill, text, secondary } = paint(state, dark);

            expect(contrast(parse(fill), parse(text)), `${state} text`).toBeGreaterThanOrEqual(4.5);
            expect(contrast(parse(fill), parse(secondary)), `${state} secondary`).toBeGreaterThanOrEqual(4.5);
        }

        for (const color of COLORS) {
            expect(contrast(parse(ink(color, 'key', dark)), dark ? 0x11161d : 0xffffff), `${color} ink`).toBeGreaterThanOrEqual(4.5);
        }
    });

    it('shows what is happening, not which talkgroup it is', () => {
        expect(paint('active', false).fill).toBe('#ffb47e');
        expect(paint('encrypted', false).fill).toBe('#c7b5ff');
        expect(paint('active', false)).not.toEqual(paint('encrypted', false));
    });

    it('gives a clear audio alert a red border', () => {
        expect(paint('clear', false)).toMatchObject({ fill: paint('active', false).fill, border: '#d92d20' });
        expect(paint('hang-clear', true).border).toBe('#d92d20');
    });

    it('colours each talkgroup in the log, with its own colour or a fixed one', () => {
        expect(ink(null, 'a', false)).toBe(ink('#000000', 'a', false));
        expect(ink(null, 'a', false)).toBe(ink(null, 'a', false));
        expect(ink(null, 'a', false)).not.toBe(ink(null, 'b', false));
        expect(ink('#0066cc', 'a', false)).toBe(ink('#0066cc', 'b', false));
    });
});
