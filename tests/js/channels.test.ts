import { describe, expect, it } from 'vite-plus/test';
import { channelDetails, channelState } from '../../resources/js/console/channels';
import type { Channel } from '../../resources/js/console/types';

const channel = (changes: Partial<Channel>): Channel => ({
    key: '1',
    name: 'Control',
    system: 'Demo',
    site: 'North',
    frequency: 413312500,
    decoder: 'P25_PHASE1',
    state: 'CONTROL',
    ...changes,
});

describe('the channel strip', () => {
    it('leaves out what the name of the channel already says', () => {
        expect(channelDetails(channel({}))).toEqual(['North', '413.31250 MHz']);
        expect(channelDetails(channel({ name: 'Control 413.3125', site: 'Site 413.3125' }))).toEqual([]);
        expect(channelDetails(channel({ name: 'North' }))).toEqual(['413.31250 MHz']);
        expect(channelDetails(channel({ site: null, frequency: null }))).toEqual([]);
    });

    it('expects a control channel to be heard all the time', () => {
        expect(channelState(channel({}))).toBe('locked');
        expect(channelState(channel({ state: 'IDLE' }))).toBe('searching');
        expect(channelState(channel({ state: 'IDLE', decoder: 'NBFM' }))).toBe('stopped');
    });
});
