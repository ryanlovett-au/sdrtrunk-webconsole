/**
 * Mixes calls into two speakers. The rules are those of sdrtrunk's desktop console (ConsoleVoice, VoiceGain and
 * SoftLimiter). Runs in the audio thread, and knows nothing about the page.
 */
export const SAMPLE_RATE = 48_000;

/**
 * Audio that is collected before a call starts to play. sdrtrunk delivers it in bursts up to about 340 ms apart, so
 * with less the sound would stutter.
 */
export const PREBUFFER_SAMPLES = 0.4 * SAMPLE_RATE;

/** Audio that is collected to go on after a call ran dry */
export const REBUFFER_SAMPLES = 0.3 * SAMPLE_RATE;

/** With more than this waiting, a call has fallen behind and skips ahead */
export const MAXIMUM_SAMPLES = 1.5 * SAMPLE_RATE;

/** A call that gets no more audio, and whose end was never heard */
const STALL_SAMPLES = 10 * SAMPLE_RATE;

/** 5 ms from silent to full volume, which avoids clicks */
const RAMP_STEP = 1 / (0.005 * SAMPLE_RATE);

const LIMITER_THRESHOLD = 0.89;

const LIMITER_RELEASE = 1 - Math.exp(-1 / (0.15 * SAMPLE_RATE));

export interface Gains {
    left: number;
    right: number;
}

export class Mixer {
    private readonly voices = new Map<number, Voice>();

    private readonly limiters = [new Limiter(), new Limiter()];

    /** Sets how loud a call is on each side, and announces it when it is new. */
    setGains(id: number, gains: Gains): void {
        const voice = this.voices.get(id);

        if (voice) {
            voice.target = gains;
        } else {
            this.voices.set(id, new Voice(gains));
        }
    }

    add(id: number, samples: Float32Array): void {
        this.voices.get(id)?.add(samples);
    }

    /** There is no more audio for this call. What was received still plays. */
    end(id: number): void {
        const voice = this.voices.get(id);

        if (voice) {
            voice.ended = true;
        }
    }

    clear(): void {
        this.voices.clear();
    }

    process(left: Float32Array, right: Float32Array): void {
        left.fill(0);
        right.fill(0);

        for (const [id, voice] of this.voices) {
            voice.mixInto(left, right);

            if (voice.isFinished()) {
                this.voices.delete(id);
            }
        }

        this.limiters[0].process(left);
        this.limiters[1].process(right);
    }

    /** The loudest sample of each playing call since the last time, before its volume is applied. */
    takeLevels(): [number, number][] {
        return [...this.voices].map(([id, voice]) => [id, voice.takePeak()]);
    }

    get size(): number {
        return this.voices.size;
    }
}

class Voice {
    target: Gains;

    ended = false;

    private readonly current: Gains;

    private chunks: Float32Array[] = [];

    /** Samples already played of the first chunk */
    private offset = 0;

    private buffered = 0;

    private playing = false;

    private started = false;

    private waited = 0;

    private peak = 0;

    constructor(gains: Gains) {
        this.target = gains;
        this.current = { ...gains };
    }

    add(samples: Float32Array): void {
        this.chunks.push(samples);
        this.buffered += samples.length;
        this.waited = 0;

        if (this.buffered > MAXIMUM_SAMPLES) {
            this.skip(this.buffered - PREBUFFER_SAMPLES);
        }
    }

    mixInto(left: Float32Array, right: Float32Array): void {
        const length = left.length;

        if (!this.playing) {
            const enough = this.buffered >= (this.started ? REBUFFER_SAMPLES : PREBUFFER_SAMPLES);

            if (!enough && !(this.ended && this.buffered > 0)) {
                this.waited += length;

                return;
            }

            this.playing = this.started = true;
        }

        if (this.buffered < length && !this.ended) {
            this.playing = false;

            return;
        }

        for (let i = 0; i < length && this.buffered > 0; i++) {
            const chunk = this.chunks[0];
            const sample = chunk[this.offset++];
            this.buffered--;

            if (this.offset === chunk.length) {
                this.chunks.shift();
                this.offset = 0;
            }

            this.peak = Math.max(this.peak, Math.abs(sample));
            this.current.left = approach(this.current.left, this.target.left);
            this.current.right = approach(this.current.right, this.target.right);
            left[i] += sample * this.current.left;
            right[i] += sample * this.current.right;
        }
    }

    isFinished(): boolean {
        return this.ended ? this.buffered === 0 : this.waited > STALL_SAMPLES;
    }

    takePeak(): number {
        const peak = this.peak;
        this.peak = 0;

        return peak;
    }

    private skip(samples: number): void {
        let remaining = Math.floor(samples);
        this.buffered -= remaining;

        while (remaining > 0) {
            const available = this.chunks[0].length - this.offset;

            if (available > remaining) {
                this.offset += remaining;

                return;
            }

            remaining -= available;
            this.chunks.shift();
            this.offset = 0;
        }
    }
}

/** Turns the sound down as soon as it gets too loud, and slowly up again. */
class Limiter {
    private gain = 1;

    process(samples: Float32Array): void {
        for (let i = 0; i < samples.length; i++) {
            const sample = Number.isFinite(samples[i]) ? samples[i] : 0;
            const magnitude = Math.abs(sample);
            const required = magnitude > LIMITER_THRESHOLD ? LIMITER_THRESHOLD / magnitude : 1;
            this.gain = Math.min(required, this.gain + (1 - this.gain) * LIMITER_RELEASE);
            samples[i] = Math.max(-1, Math.min(1, sample * this.gain));
        }
    }
}

function approach(current: number, target: number): number {
    return current < target ? Math.min(current + RAMP_STEP, target) : Math.max(current - RAMP_STEP, target);
}
