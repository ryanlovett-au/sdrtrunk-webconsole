import type { Gains } from './mixer';

export type Pan = 'left' | 'both' | 'right';

export interface CardSettings {
    /** 0 to 1 */
    volume: number;
    pan: Pan;
    muted: boolean;
}

export const DEFAULT_SETTINGS: Readonly<CardSettings> = { volume: 1, pan: 'both', muted: false };

export function isDefault({ volume, pan, muted }: CardSettings): boolean {
    return volume === DEFAULT_SETTINGS.volume && pan === DEFAULT_SETTINGS.pan && muted === DEFAULT_SETTINGS.muted;
}

export const SILENT: Readonly<Gains> = { left: 0, right: 0 };

/** The volume of a card on each speaker. A call on both sides is as loud on each as it would be on one. */
export function gainsOf({ volume, pan, muted }: CardSettings): Gains {
    const gain = muted ? 0 : volume;

    return { left: pan === 'right' ? 0 : gain, right: pan === 'left' ? 0 : gain };
}

/** The gains of a card, turned down by the volume of its group. */
export function scaled({ left, right }: Gains, volume: number): Gains {
    return { left: left * volume, right: right * volume };
}

/** How far a level meter goes for a peak, from 0 at -48 dB to 1 at full scale. */
export function meterOf(peak: number): number {
    return peak <= 0 ? 0 : Math.max(0, Math.min(1, 1 + (20 * Math.log10(peak)) / 48));
}

/** Conveniences for this browser only. Storage can be unavailable, for example in a private window. */
export function remembered<T>(key: string, fallback: T): T {
    try {
        return JSON.parse(localStorage.getItem(key) ?? 'null') ?? fallback;
    } catch {
        return fallback;
    }
}

export function remember(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // It is only forgotten on the next visit
    }
}
