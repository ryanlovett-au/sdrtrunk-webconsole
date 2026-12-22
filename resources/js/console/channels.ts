import type { Channel, Instance } from './types';

export type ChannelState = 'locked' | 'searching' | 'stopped';

export function channelState(channel: Channel): ChannelState {
    if (['CONTROL', 'ACTIVE', 'CALL', 'DATA', 'ENCRYPTED'].includes(channel.state ?? '')) {
        return 'locked';
    }

    // Silence is normal on a conventional channel, but a control channel always transmits
    return ['NBFM', 'AM'].includes(channel.decoder ?? '') ? 'stopped' : 'searching';
}

/**
 * One state for an sdrtrunk, as a phone shows it: receiving when any of its channels is, without a signal when one of
 * them should have one, and otherwise quiet. Not connected counts as without a signal.
 */
export function instanceState(instance: Instance): ChannelState {
    if (!instance.online) {
        return 'searching';
    }

    const states = instance.channels.map(channelState);

    return states.includes('locked') ? 'locked' : states.includes('searching') ? 'searching' : 'stopped';
}

export const CHANNEL_LABELS: Record<ChannelState, string> = { locked: 'Receiving', searching: 'No signal', stopped: 'Quiet' };

export function channelTitle(channel: Channel): string {
    return channel.name || channel.site || channel.system || 'Channel';
}

/** The site and frequency, without what the title already says. Channels and sites are often named after the frequency. */
export function channelDetails(channel: Channel): string[] {
    const title = channelTitle(channel);
    const megahertz = channel.frequency ? String(channel.frequency / 1e6) : '';
    const details = [];

    if (channel.site && !title.includes(channel.site) && !(megahertz && channel.site.includes(megahertz))) {
        details.push(channel.site);
    }

    if (megahertz && !title.includes(megahertz)) {
        details.push(`${(channel.frequency! / 1e6).toFixed(5)} MHz`);
    }

    return details;
}
