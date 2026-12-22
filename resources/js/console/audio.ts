import { type Decoder, decoderFactory } from './decoder';
import { type Gains, SAMPLE_RATE } from './mixer';
import type { MixerLevels, MixerMessage } from './mixer.worklet';
import workletUrl from './mixer.worklet.ts?worker&url';

const TYPE_AUDIO = 1;

const HEADER_BYTES = 8;

/** The relay reports the end of a call just before it sends the last of its audio */
const END_DELAY_MS = 500;

/** The clear audio alert, as sdrtrunk's desktop console plays it: two rising tones, about -12 dBFS at their peak */
const ALERT_TONES = [880, 1320];
const ALERT_TONE_S = 0.12;
const ALERT_GAP_S = 0.03;
const ALERT_RAMP_S = 0.01;
const ALERT_LEVEL = 0.25;

/** Safari's Audio Session API, which other browsers don't have */
interface AudioSessionNavigator {
    audioSession?: { type: string };
}

/**
 * Plays the audio messages of the relay, see docs/protocol.md.
 *
 * Phones stop the sound of a page when the screen locks, unless it plays as media would. So the page asks for a playback
 * audio session (Safari), and on a touch screen the sound goes through an audio element, which the phone also shows on
 * its lock screen.
 */
export class AudioEngine {
    private context: AudioContext | null = null;

    /** On a touch screen, what plays the sound */
    private player: HTMLAudioElement | null = null;

    private lastVolume = 1;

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
        this.lastVolume = volume;

        if (!this.context) {
            const session = (navigator as AudioSessionNavigator).audioSession;

            if (session) {
                // Goes on when the screen locks, and isn't muted by the silent switch
                session.type = 'playback';
            }

            const context = new AudioContext({ sampleRate: SAMPLE_RATE, latencyHint: 'interactive' });
            this.context = context;
            context.onstatechange = () => this.onState(context === this.context && context.state === 'running');

            // Started now, while the click that turned the sound on still allows it
            const output = matchMedia('(pointer: coarse)').matches ? this.play(context) : context.destination;

            [this.createDecoder] = await Promise.all([decoderFactory(), context.audioWorklet.addModule(workletUrl)]);

            // Turned off again in the meantime
            if (this.context !== context) {
                return;
            }

            this.mixer = new AudioWorkletNode(context, 'console-mixer', { numberOfInputs: 0, outputChannelCount: [2] });
            this.mixer.port.onmessage = ({ data }: MessageEvent<MixerLevels>) => this.onLevels(data);
            this.volume = new GainNode(context, { gain: volume });
            this.mixer.connect(this.volume).connect(this.player ? output : context.destination);
        }

        void this.context.resume();
        void this.player?.play().catch(() => undefined);
    }

    /**
     * Plays the sound through an audio element, as media. When the browser doesn't allow that, the sound goes straight
     * to the speakers instead.
     */
    private play(context: AudioContext): AudioNode {
        const output = new MediaStreamAudioDestinationNode(context);
        const player = new Audio();
        player.srcObject = output.stream;
        this.player = player;

        player.play().catch(() => {
            if (this.player === player) {
                this.player = null;
                this.volume?.disconnect();
                this.volume?.connect(context.destination);
            }
        });

        if ('mediaSession' in navigator) {
            navigator.mediaSession.metadata = new MediaMetadata({ title: document.title, artist: 'Radio console' });
            navigator.mediaSession.setActionHandler('pause', () => this.stop());
            navigator.mediaSession.setActionHandler('play', () => void this.start(this.lastVolume));
        }

        return output;
    }

    /**
     * Picks the sound up again when the page is back in front, in case the phone stopped it.
     */
    resume(): void {
        if (this.context && this.context.state !== 'running' && this.context.state !== 'closed') {
            void this.start(this.lastVolume);
        }
    }

    stop(): void {
        const context = this.context;
        this.context = this.mixer = this.volume = null;

        if (this.player) {
            this.player.pause();
            this.player.srcObject = null;
            this.player = null;
        }

        this.endTimers.forEach(clearTimeout);
        this.endTimers.clear();
        this.decoders.forEach((decoder) => void decoder.finish());
        this.decoders.clear();
        void context?.close();
        this.onState(false);
    }

    setVolume(volume: number): void {
        this.lastVolume = volume;
        this.volume?.gain.setTargetAtTime(volume, this.volume.context.currentTime, 0.02);
    }

    /**
     * Plays the clear audio alert on the speakers that are given, whatever the volume of the card. It follows only the
     * overall volume.
     */
    alert(left: boolean, right: boolean): void {
        if (!this.context || !this.volume || (!left && !right)) {
            return;
        }

        const context = this.context;
        const speakers = new ChannelMergerNode(context, { numberOfInputs: 2 });
        speakers.connect(this.volume);

        ALERT_TONES.forEach((frequency, index) => {
            const start = context.currentTime + 0.02 + index * (ALERT_TONE_S + ALERT_GAP_S);
            const end = start + ALERT_TONE_S;
            const tone = new OscillatorNode(context, { frequency });
            const envelope = new GainNode(context, { gain: 0 });
            envelope.gain.setValueAtTime(0, start);
            envelope.gain.linearRampToValueAtTime(ALERT_LEVEL, start + ALERT_RAMP_S);
            envelope.gain.setValueAtTime(ALERT_LEVEL, end - ALERT_RAMP_S);
            envelope.gain.linearRampToValueAtTime(0, end);
            tone.connect(envelope);

            if (left) {
                envelope.connect(speakers, 0, 0);
            }

            if (right) {
                envelope.connect(speakers, 0, 1);
            }

            tone.start(start);
            tone.stop(end);

            if (index === ALERT_TONES.length - 1) {
                tone.onended = () => speakers.disconnect();
            }
        });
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
