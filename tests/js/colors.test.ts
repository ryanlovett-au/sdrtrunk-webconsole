import { describe, expect, it } from 'vite-plus/test';
import { type CardState, contrast, ink, paint, parse } from '../../resources/js/console/colors';

const COLORS = [null, '#000000', '#ffffff', '#cc2200', '#0066cc', '#229944', '#101010', '#ffff00', '#000080', '#ff00ff', '#808080'];
const STATES: CardState[] = ['idle', 'active', 'encrypted', 'hang', 'hang-encrypted'];

describe('card colours', () => {
    it.each([false, true])('are readable for every talkgroup colour (dark: %s)', (dark) => {
        for (const color of COLORS) {
            for (const state of STATES) {
                const { fill, text, secondary } = paint(color, 'key', state, dark);

                expect(contrast(parse(fill), parse(text)), `${color} ${state} text`).toBeGreaterThanOrEqual(4.5);
                expect(contrast(parse(fill), parse(secondary)), `${color} ${state} secondary`).toBeGreaterThanOrEqual(4.5);
            }

            expect(contrast(parse(ink(color, 'key', dark)), dark ? 0x11161d : 0xffffff), `${color} ink`).toBeGreaterThanOrEqual(4.5);
        }
    });

    it('gives talkgroups without a colour a fixed one', () => {
        expect(paint(null, 'a', 'active', false)).toEqual(paint('#000000', 'a', 'active', false));
        expect(paint(null, 'a', 'active', false)).not.toEqual(paint(null, 'b', 'active', false));
    });
});
