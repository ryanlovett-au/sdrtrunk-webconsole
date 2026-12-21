import type { Channel } from './types';

export type ChannelState = 'locked' | 'searching' | 'stopped';

export function channelState(channel: Channel): ChannelState {
    if (['CONTROL', 'ACTIVE', 'CALL', 'DATA', 'ENCRYPTED'].includes(channel.state ?? '')) {
        return 'locked';
    }

    // Silence is normal on a conventional channel, but a control channel always transmits
    return ['NBFM', 'AM'].includes(channel.decoder ?? '') ? 'stopped' : 'searching';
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
