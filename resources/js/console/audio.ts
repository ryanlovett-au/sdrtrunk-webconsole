import { type Decoder, decoderFactory } from './decoder';
import { type Gains, SAMPLE_RATE } from './mixer';
import type { MixerLevels, MixerMessage } from './mixer.worklet';
import workletUrl from './mixer.worklet.ts?worker&url';

const TYPE_AUDIO = 1;

const HEADER_BYTES = 8;

/** The relay reports the end of a call just before it sends the last of its audio */
const END_DELAY_MS = 500;

/**
 * Plays the audio messages of the relay, see docs/protocol.md.
 */
export class AudioEngine {
    private context: AudioContext | null = null;

    private mixer: AudioWorkletNode | null = null;

    private volume: GainNode | null = null;

    private createDecoder: ((onSamples: (samples: Float32Array<ArrayBuffer>) => void) => Decoder) | null = null;

    private readonly decoders = new Map<number, Decoder>();

    private readonly endTimers = new Map<number, ReturnType<typeof setTimeout>>();

    /**
     * @param onLevels receives the peak of each call that is playing
     * @param onState told when the sound starts or stops, also when the browser does that by itself
     */
    constructor(
        private readonly onLevels: (levels: MixerLevels) => void,
        private readonly onState: (running: boolean) => void,
    ) {}

    /**
     * Turns the sound on. Browsers only allow this after the user clicked or typed something on the page, and
     * otherwise leave the sound suspended, in which case this can be called again.
     */
    async start(volume: number): Promise<void> {
        if (!this.context) {
            const context = new AudioContext({ sampleRate: SAMPLE_RATE, latencyHint: 'interactive' });
            this.context = context;
            context.onstatechange = () => this.onState(context === this.context && context.state === 'running');

            [this.createDecoder] = await Promise.all([decoderFactory(), context.audioWorklet.addModule(workletUrl)]);

            // Turned off again in the meantime
            if (this.context !== context) {
                return;
            }

            this.mixer = new AudioWorkletNode(context, 'console-mixer', { numberOfInputs: 0, outputChannelCount: [2] });
            this.mixer.port.onmessage = ({ data }: MessageEvent<MixerLevels>) => this.onLevels(data);
            this.volume = new GainNode(context, { gain: volume });
            this.mixer.connect(this.volume).connect(context.destination);
        }

        void this.context.resume();
    }

    stop(): void {
        const context = this.context;
        this.context = this.mixer = this.volume = null;
        this.endTimers.forEach(clearTimeout);
        this.endTimers.clear();
        this.decoders.forEach((decoder) => void decoder.finish());
        this.decoders.clear();
        void context?.close();
        this.onState(false);
    }

    setVolume(volume: number): void {
        this.volume?.gain.setTargetAtTime(volume, this.volume.context.currentTime, 0.02);
    }

    /** How loud a call is. Has to be known before its audio arrives. */
    setGains(id: number, gains: Gains): void {
        this.post({ type: 'gains', id, gains });
    }

    receive(message: ArrayBuffer): void {
        const view = new DataView(message);

        if (!this.createDecoder || !this.mixer || view.getUint8(0) !== TYPE_AUDIO) {
            return;
        }

        const id = view.getUint32(1);
        const decoder = this.decoders.get(id) ?? this.addDecoder(id);

        for (let count = view.getUint8(7), offset = HEADER_BYTES; count > 0; count--) {
            const length = view.getUint16(offset);
            decoder.decode(new Uint8Array(message, offset + 2, length));
            offset += 2 + length;
        }
    }

    /** The call has ended. The audio that is still on its way is played. */
    end(id: number): void {
        if (!this.endTimers.has(id)) {
            this.endTimers.set(
                id,
                setTimeout(async () => {
                    this.endTimers.delete(id);
                    const decoder = this.decoders.get(id);
                    this.decoders.delete(id);
                    await decoder?.finish();
                    this.post({ type: 'end', id });
                }, END_DELAY_MS),
            );
        }
    }

    /** Ends every call, because the connection was lost. */
    endAll(): void {
        [...this.decoders.keys()].forEach((id) => this.end(id));
    }

    private addDecoder(id: number): Decoder {
        const decoder = this.createDecoder!((samples) => this.post({ type: 'audio', id, samples }, [samples.buffer]));
        this.decoders.set(id, decoder);

        return decoder;
    }

    private post(message: MixerMessage, transfer: Transferable[] = []): void {
        this.mixer?.port.postMessage(message, transfer);
    }
}
