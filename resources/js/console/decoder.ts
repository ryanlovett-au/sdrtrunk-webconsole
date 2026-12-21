import { SAMPLE_RATE } from './mixer';

/** Decodes the Opus packets of one call. */
export interface Decoder {
    decode(packet: Uint8Array): void;
    /** Resolves when everything was decoded, after which the decoder can't be used again. */
    finish(): Promise<void>;
}

type OnSamples = (samples: Float32Array<ArrayBuffer>) => void;

export async function decoderFactory(): Promise<(onSamples: OnSamples) => Decoder> {
    if (await supportsWebCodecs()) {
        return (onSamples) => new WebCodecsDecoder(onSamples);
    }

    // Only browsers that need it download this
    const { OpusDecoder } = await import('opus-decoder');

    return (onSamples) => {
        const decoder = new OpusDecoder({ channels: 1, sampleRate: SAMPLE_RATE });
        let queue: Promise<void> = decoder.ready;

        return {
            decode(packet) {
                queue = queue.then(() => {
                    const { channelData, samplesDecoded } = decoder.decodeFrame(packet);

                    if (samplesDecoded > 0) {
                        // Copied, because the decoder uses its own memory again
                        onSamples(new Float32Array(channelData[0].subarray(0, samplesDecoded)));
                    }
                });
            },
            finish: () => queue.then(() => decoder.free()),
        };
    };
}

async function supportsWebCodecs(): Promise<boolean> {
    if (typeof AudioDecoder === 'undefined') {
        return false;
    }

    try {
        return (await AudioDecoder.isConfigSupported(CONFIG)).supported === true;
    } catch {
        return false;
    }
}

const CONFIG = { codec: 'opus', sampleRate: SAMPLE_RATE, numberOfChannels: 1 };

const PACKET_MICROSECONDS = 20_000;

class WebCodecsDecoder implements Decoder {
    private readonly decoder: AudioDecoder;

    private timestamp = 0;

    constructor(onSamples: OnSamples) {
        this.decoder = new AudioDecoder({
            output(data) {
                const samples = new Float32Array(data.numberOfFrames);
                data.copyTo(samples, { planeIndex: 0, format: 'f32-planar' });
                data.close();
                onSamples(samples);
            },
            // The decoder closes itself. The rest of this call is silent, and other calls are not affected.
            error: (error) => console.warn('A call could not be decoded.', error),
        });
        this.decoder.configure(CONFIG);
    }

    decode(packet: Uint8Array): void {
        if (this.decoder.state === 'configured') {
            this.decoder.decode(new EncodedAudioChunk({ type: 'key', timestamp: this.timestamp, data: packet as Uint8Array<ArrayBuffer> }));
            this.timestamp += PACKET_MICROSECONDS;
        }
    }

    async finish(): Promise<void> {
        if (this.decoder.state === 'configured') {
            await this.decoder.flush().catch(() => {});
        }

        if (this.decoder.state !== 'closed') {
            this.decoder.close();
        }
    }
}
