import { type Gains, Mixer, SAMPLE_RATE } from './mixer';

/** What the page tells the audio thread. */
export type MixerMessage =
    | { type: 'gains'; id: number; gains: Gains }
    | { type: 'audio'; id: number; samples: Float32Array }
    | { type: 'end'; id: number }
    | { type: 'clear' };

/** What the audio thread tells the page, about 20 times a second while calls are playing: the peak of each call
 * and how many times it ran dry. */
export type MixerLevels = [id: number, peak: number, gaps: number][];

// The audio thread has its own globals, which TypeScript has no types for
declare class AudioWorkletProcessor {
    readonly port: MessagePort;
}
declare function registerProcessor(name: string, processor: typeof AudioWorkletProcessor): void;

const LEVEL_INTERVAL = SAMPLE_RATE / 20;

class MixerProcessor extends AudioWorkletProcessor {
    private readonly mixer = new Mixer();

    private sinceLevels = 0;

    constructor() {
        super();

        this.port.onmessage = ({ data }: MessageEvent<MixerMessage>) => {
            switch (data.type) {
                case 'gains':
                    this.mixer.setGains(data.id, data.gains);
                    break;
                case 'audio':
                    this.mixer.add(data.id, data.samples);
                    break;
                case 'end':
                    this.mixer.end(data.id);
                    break;
                case 'clear':
                    this.mixer.clear();
                    break;
            }
        };
    }

    process(_inputs: Float32Array[][], [[left, right]]: Float32Array[][]): boolean {
        this.mixer.process(left, right);
        this.sinceLevels += left.length;

        if (this.sinceLevels >= LEVEL_INTERVAL) {
            this.sinceLevels = 0;

            if (this.mixer.size > 0) {
                this.port.postMessage(this.mixer.takeLevels() satisfies MixerLevels);
            }
        }

        return true;
    }
}

registerProcessor('console-mixer', MixerProcessor);
