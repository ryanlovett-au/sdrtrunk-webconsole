import { expect, it } from 'vite-plus/test';
import { gainsOf, meterOf, scaled } from '../../resources/js/console/settings';

it.each([
    ['left', false, { left: 0.5, right: 0 }],
    ['both', false, { left: 0.5, right: 0.5 }],
    ['right', false, { left: 0, right: 0.5 }],
    ['both', true, { left: 0, right: 0 }],
] as const)('sends a card on %s to the right speakers (muted: %s)', (pan, muted, gains) => {
    expect(gainsOf({ volume: 0.5, pan, muted })).toEqual(gains);
});

it('turns a card down by the volume of its group', () => {
    expect(scaled(gainsOf({ volume: 0.5, pan: 'left', muted: false }), 0.5)).toEqual({ left: 0.25, right: 0 });
});

it('shows levels in decibels', () => {
    expect([0, 0.001, 1, 2].map(meterOf)).toEqual([0, 0, 1, 1]);
    expect(meterOf(0.0631)).toBeCloseTo(0.5, 2);
});
