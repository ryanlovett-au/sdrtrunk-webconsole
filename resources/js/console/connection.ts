import type { RelayMessage } from './types';

const RETRY_MIN_MS = 1000;
const RETRY_MAX_MS = 30_000;
const PING_MS = 25_000;

/** Close code of the relay for a user who was disabled */
const CLOSE_DISABLED = 4403;

/** Where the relay is: at the configured address, or else at /console on the address of the page. */
export function relayAddress(configured: string | null, page: { protocol: string; host: string }): string {
    return configured || `${page.protocol.replace('http', 'ws')}//${page.host}/console`;
}

export interface ConnectionHandlers {
    message: (message: RelayMessage) => void;
    audio: (message: ArrayBuffer) => void;
    status: (connected: boolean) => void;
    /** The user is no longer signed in, or was disabled */
    signedOut: () => void;
}

/**
 * Keeps the page connected to the relay. Every connection starts with a new one-time ticket from the app.
 */
export class Connection {
    private socket: WebSocket | null = null;

    private retryDelay = RETRY_MIN_MS;

    private retryTimer: ReturnType<typeof setTimeout> | undefined;

    private pingTimer: ReturnType<typeof setInterval> | undefined;

    private answered = true;

    private stopped = false;

    constructor(
        private readonly relayUrl: string,
        private readonly ticketUrl: string,
        private readonly csrfToken: string,
        private readonly handlers: ConnectionHandlers,
    ) {}

    async start(): Promise<void> {
        let response: Response;

        try {
            response = await fetch(this.ticketUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrfToken },
            });
        } catch {
            this.retry();

            return;
        }

        if ([401, 403, 419].includes(response.status) || response.redirected) {
            this.handlers.signedOut();
        } else if (!response.ok) {
            this.retry();
        } else {
            const { ticket } = (await response.json()) as { ticket: string };

            if (!this.stopped) {
                this.open(ticket);
            }
        }
    }

    stop(): void {
        this.stopped = true;
        clearTimeout(this.retryTimer);
        clearInterval(this.pingTimer);
        this.socket?.close();
        this.socket = null;
    }

    send(message: Record<string, unknown>): void {
        if (this.socket?.readyState === WebSocket.OPEN) {
            this.socket.send(JSON.stringify(message));
        }
    }

    private open(ticket: string): void {
        const socket = new WebSocket(this.relayUrl);
        socket.binaryType = 'arraybuffer';
        this.socket = socket;

        socket.onopen = () => {
            this.send({ type: 'auth', ticket });
            this.answered = true;
            this.pingTimer = setInterval(() => this.checkAlive(), PING_MS);
        };

        socket.onmessage = (event: MessageEvent) => {
            this.answered = true;

            if (typeof event.data !== 'string') {
                this.handlers.audio(event.data as ArrayBuffer);

                return;
            }

            const message = JSON.parse(event.data) as RelayMessage;

            if (message.type === 'ready') {
                this.retryDelay = RETRY_MIN_MS;
                this.handlers.status(true);
            }

            this.handlers.message(message);
        };

        socket.onclose = (event: CloseEvent) => this.closed(socket, event.code);
    }

    private closed(socket: WebSocket, code: number): void {
        if (this.socket !== socket) {
            return;
        }

        this.socket = null;
        clearInterval(this.pingTimer);
        this.handlers.status(false);

        if (code === CLOSE_DISABLED) {
            this.handlers.signedOut();
        } else {
            this.retry();
        }
    }

    /** A connection can be dead for minutes before the browser notices, for example after the computer slept. */
    private checkAlive(): void {
        const socket = this.socket;

        if (!this.answered && socket) {
            this.closed(socket, 0);
            socket.close();

            return;
        }

        this.answered = false;
        this.send({ type: 'ping' });
    }

    private retry(): void {
        if (this.stopped) {
            return;
        }

        this.retryTimer = setTimeout(() => void this.start(), this.retryDelay * (0.75 + Math.random() * 0.5));
        this.retryDelay = Math.min(this.retryDelay * 2, RETRY_MAX_MS);
    }
}
