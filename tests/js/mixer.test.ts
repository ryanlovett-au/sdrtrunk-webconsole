import { describe, expect, it } from 'vite-plus/test';
import { MAXIMUM_SAMPLES, Mixer, PREBUFFER_SAMPLES, REBUFFER_SAMPLES, SAMPLE_RATE } from '../../resources/js/console/mixer';

const BLOCK = 128;

/** 20 ms, as one Opus packet */
const PACKET = 0.02 * SAMPLE_RATE;

const constant = (value: number, length: number) => new Float32Array(length).fill(value);

function play(mixer: Mixer, samples: number): { left: number[]; right: number[] } {
    const result = { left: [] as number[], right: [] as number[] };

    for (let played = 0; played < samples; played += BLOCK) {
        const [left, right] = [new Float32Array(BLOCK), new Float32Array(BLOCK)];
        mixer.process(left, right);
        result.left.push(...left);
        result.right.push(...right);
    }

    return result;
}

const loudest = (samples: number[]) => samples.reduce((peak, sample) => Math.max(peak, Math.abs(sample)), 0);

describe('Mixer', () => {
    it('waits until enough audio has arrived', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        mixer.add(1, constant(0.5, PREBUFFER_SAMPLES - 1));
        expect(loudest(play(mixer, 1000).left)).toBe(0);

        mixer.add(1, constant(0.5, 1));
        expect(play(mixer, BLOCK).left).toEqual(Array(BLOCK).fill(0.5));
    });

    it('plays a call that is shorter than that when it has ended, all of it', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        mixer.add(1, constant(0.5, 1000));
        mixer.end(1);

        const { left } = play(mixer, 5000);
        expect(left.filter((sample) => sample !== 0)).toHaveLength(1000);
        expect(mixer.size).toBe(0);
    });

    it('plays without a gap while audio arrives in bursts, as sdrtrunk sends it', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        const output: number[] = [];
        const burst = 0.34 * SAMPLE_RATE;

        for (let i = 0; i < 20; i++) {
            for (let j = 0; j < 17; j++) {
                mixer.add(1, constant(0.5, PACKET));
            }
            output.push(...play(mixer, burst).left);
        }

        const start = output.findIndex((sample) => sample !== 0);
        expect(output.slice(start).every((sample) => sample === 0.5)).toBe(true);
    });

    it('collects audio again after running dry', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        mixer.add(1, constant(0.5, PREBUFFER_SAMPLES));
        play(mixer, PREBUFFER_SAMPLES + BLOCK);

        mixer.add(1, constant(0.5, REBUFFER_SAMPLES - BLOCK));
        expect(loudest(play(mixer, BLOCK).left)).toBe(0);
        mixer.add(1, constant(0.5, BLOCK));
        expect(loudest(play(mixer, BLOCK).left)).toBe(0.5);
    });

    it('skips ahead when it has fallen behind', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });

        // Packets that count up, so that what is played tells how far it is
        for (let i = 0; i <= MAXIMUM_SAMPLES / PACKET; i++) {
            mixer.add(1, constant(i / 1000, PACKET));
        }

        const last = MAXIMUM_SAMPLES / PACKET;
        expect(play(mixer, BLOCK).left[0]).toBeCloseTo((last + 1 - PREBUFFER_SAMPLES / PACKET) / 1000, 5);
    });

    it('sends each call to its side and adds up those on the same side', () => {
        const mixer = new Mixer();
        const gains = { 1: { left: 1, right: 0 }, 2: { left: 0.5, right: 0 }, 3: { left: 0, right: 1 }, 4: { left: 0, right: 0 } };

        for (const [id, gain] of Object.entries(gains)) {
            mixer.setGains(Number(id), gain);
            mixer.add(Number(id), constant(0.2, PREBUFFER_SAMPLES));
        }

        const { left, right } = play(mixer, BLOCK);
        expect(left[0]).toBeCloseTo(0.3, 5);
        expect(right[0]).toBeCloseTo(0.2, 5);
    });

    it('changes volume gradually', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        mixer.add(1, constant(0.5, PREBUFFER_SAMPLES));
        play(mixer, BLOCK);
        mixer.setGains(1, { left: 0, right: 1 });

        const { left, right } = play(mixer, 512);
        const steps = left.slice(1).map((sample, i) => Math.abs(sample - left[i]));
        expect(Math.max(...steps)).toBeLessThan(0.01);
        expect(left.at(-1)).toBe(0);
        expect(right.at(-1)).toBe(0.5);
    });

    it('never gets louder than the speakers can take', () => {
        const mixer = new Mixer();

        for (let id = 0; id < 10; id++) {
            mixer.setGains(id, { left: 1, right: 1 });
            mixer.add(id, constant(0.9, PREBUFFER_SAMPLES));
        }

        expect(loudest(play(mixer, 5000).left)).toBeLessThanOrEqual(0.9);
    });

    it('reports how loud a call is before its volume is applied', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 0.1, right: 0 });
        mixer.add(1, constant(0.5, PREBUFFER_SAMPLES));
        play(mixer, BLOCK);

        expect(mixer.takeLevels()).toEqual([[1, 0.5]]);
        expect(mixer.takeLevels()).toEqual([[1, 0]]);
    });

    it('forgets a call whose end was never heard, and audio of unknown calls', () => {
        const mixer = new Mixer();
        mixer.setGains(1, { left: 1, right: 1 });
        mixer.add(2, constant(0.5, PREBUFFER_SAMPLES));
        play(mixer, 11 * SAMPLE_RATE);

        expect(mixer.size).toBe(0);
    });
});
