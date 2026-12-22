/**
 * Card colours, as in sdrtrunk's desktop console (ConsoleCardColors). A card's colour says what is happening on it:
 * orange for a call in the clear, purple for an encrypted one, and a red border for a call in the clear on a talkgroup that
 * is normally encrypted (a clear audio alert). Talkgroups have colours of their own only in the
 * activity log. Every text colour keeps a contrast of at least 4.5:1 on its background.
 */
export type CardState = 'idle' | 'active' | 'encrypted' | 'clear' | 'hang' | 'hang-encrypted' | 'hang-clear';

/** How a card looks: a call that isn't heard because the card is muted looks different */
export type Look = CardState | 'muted';

export interface Paint {
    fill: string;
    border: string;
    text: string;
    secondary: string;
}

interface Palette {
    idleFill: number;
    idleBorder: number;
    idleText: number;
    idleSecondary: number;
    activeText: number;
    activeSecondary: number;
    tintText: number;
    tintSecondary: number;
    encryptedFill: number;
    encryptedBorder: number;
    mutedTint: number;
    hangTint: number;
    logBackground: number;
}

const LIGHT: Palette = {
    idleFill: 0xf5f7fa,
    idleBorder: 0xaeb7c2,
    idleText: 0x10233a,
    idleSecondary: 0x4a5868,
    activeText: 0x10233a,
    activeSecondary: 0x1f2e3f,
    tintText: 0x10233a,
    tintSecondary: 0x1f2e3f,
    encryptedFill: 0xc7b5ff,
    encryptedBorder: 0x5b3fb8,
    mutedTint: 0.38,
    hangTint: 0.16,
    logBackground: 0xffffff,
};

const DARK: Palette = {
    idleFill: 0x161c24,
    idleBorder: 0x283140,
    idleText: 0xe6edf3,
    idleSecondary: 0x9fb0c0,
    activeText: 0x0b0e13,
    activeSecondary: 0x262b31,
    tintText: 0xe6edf3,
    tintSecondary: 0xc9d4de,
    encryptedFill: 0xb794f6,
    encryptedBorder: 0xb794f6,
    mutedTint: 0.3,
    hangTint: 0.13,
    logBackground: 0x1e2a3a,
};

/** A clear audio alert: the border of its card, and the tint of the card while it hangs */
export const CLEAR_ALERT = 0xd92d20;

/** A clear audio alert: the fill of its status, with white text */
export const CLEAR_ALERT_FILL = 0xb42318;

/** A call in the clear: the orange of borders and tints */
const RECEIVE = 0xff9447;

/** How much lighter than RECEIVE a card with a call in the clear is, so that its text reads easily */
const ACTIVE_LIGHTER = 0.3;

/** Talkgroup colours in the activity log, for talkgroups without a colour of their own in sdrtrunk */
const DEFAULTS = [0xff9447, 0x6cb4ff, 0x3fd6a6, 0xf5d547, 0xd9a8ff, 0x8edb6b, 0xffbf5e, 0x9ccbff];

const MINIMUM_CONTRAST = 4.5;

const cache = new Map<string, Paint>();

export function paint(state: Look, dark: boolean): Paint {
    const id = `${state}/${dark}`;
    let result = cache.get(id);

    if (!result) {
        result = compute(lightenFor(RECEIVE, (dark ? DARK : LIGHT).activeSecondary), state, dark);
        cache.set(id, result);
    }

    return result;
}

/**
 * A readable version of the talkgroup's colour, for its name in the activity log: its own colour in sdrtrunk, or one
 * picked for it by the key.
 */
export function ink(color: string | null, key: string, dark: boolean): string {
    // sdrtrunk stores no colour as black
    const own = color ? parse(color) : 0;
    const base = lightenFor(own > 0 ? own : DEFAULTS[hash(key) % DEFAULTS.length], (dark ? DARK : LIGHT).activeSecondary);

    return hex(dark ? lightenFor(base, DARK.logBackground) : darken(base));
}

export function contrast(a: number, b: number): number {
    const [la, lb] = [luminance(a), luminance(b)];

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

export function parse(color: string): number {
    return Number.parseInt(color.replace('#', ''), 16);
}

function compute(base: number, state: Look, dark: boolean): Paint {
    const p = dark ? DARK : LIGHT;
    const border = dark ? base : darken(base);

    switch (state) {
        case 'active':
            return colors(mix(base, 0xffffff, ACTIVE_LIGHTER), border, p.activeText, p.activeSecondary);
        case 'encrypted':
            return colors(p.encryptedFill, p.encryptedBorder, p.activeText, p.activeSecondary);
        case 'clear':
            return colors(mix(base, 0xffffff, ACTIVE_LIGHTER), CLEAR_ALERT, p.activeText, p.activeSecondary);
        case 'hang-clear':
            return colors(tint(CLEAR_ALERT, p, p.hangTint), CLEAR_ALERT, p.tintText, p.tintSecondary);
        case 'muted':
            return colors(tint(base, p, p.mutedTint), border, p.tintText, p.tintSecondary);
        case 'hang':
            return colors(tint(base, p, p.hangTint), border, p.tintText, p.tintSecondary);
        case 'hang-encrypted':
            return colors(tint(dark ? p.encryptedFill : p.encryptedBorder, p, p.hangTint), p.encryptedBorder, p.tintText, p.tintSecondary);
        default:
            return colors(p.idleFill, p.idleBorder, p.idleText, p.idleSecondary);
    }
}

function colors(fill: number, border: number, text: number, secondary: number): Paint {
    return { fill: hex(fill), border: hex(border), text: hex(text), secondary: hex(secondary) };
}

/** A little of the colour on the idle card, reduced until the text is readable on it. */
function tint(color: number, p: Palette, most: number): number {
    let amount = most;
    let fill = mix(p.idleFill, color, amount);

    while (amount > 0 && Math.min(contrast(fill, p.tintText), contrast(fill, p.tintSecondary)) < MINIMUM_CONTRAST) {
        amount = Math.max(0, amount - 0.02);
        fill = mix(p.idleFill, color, amount);
    }

    return fill;
}

function lightenFor(color: number, against: number): number {
    let amount = 0;
    let result = color;

    while (contrast(result, against) < MINIMUM_CONTRAST && amount < 1) {
        amount = Math.min(1, amount + 0.05);
        result = mix(color, 0xffffff, amount);
    }

    return result;
}

function darken(color: number): number {
    let amount = 0.45;
    let result = mix(color, 0, amount);

    while (contrast(result, 0xffffff) < MINIMUM_CONTRAST && amount < 1) {
        amount = Math.min(1, amount + 0.05);
        result = mix(color, 0, amount);
    }

    return result;
}

function mix(from: number, to: number, amount: number): number {
    const channel = (shift: number) => {
        const [a, b] = [(from >> shift) & 0xff, (to >> shift) & 0xff];

        return Math.round(a + (b - a) * amount) << shift;
    };

    return channel(16) | channel(8) | channel(0);
}

function luminance(color: number): number {
    const linear = (shift: number) => {
        const value = ((color >> shift) & 0xff) / 255;

        return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    };

    return 0.2126 * linear(16) + 0.7152 * linear(8) + 0.0722 * linear(0);
}

function hash(text: string): number {
    let result = 0;

    for (const character of text) {
        result = (result * 31 + character.charCodeAt(0)) >>> 0;
    }

    return result;
}

export function hex(color: number): string {
    return `#${color.toString(16).padStart(6, '0')}`;
}
