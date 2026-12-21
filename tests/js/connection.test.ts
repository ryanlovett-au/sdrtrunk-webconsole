import { expect, it } from 'vite-plus/test';
import { relayAddress } from '../../resources/js/console/connection';

it('finds the relay', () => {
    const page = { protocol: 'https:', host: 'console.example.com' };

    expect(relayAddress(null, page)).toBe('wss://console.example.com/console');
    expect(relayAddress('', page)).toBe('wss://console.example.com/console');
    expect(relayAddress('ws://localhost:6006/console', page)).toBe('ws://localhost:6006/console');
    expect(relayAddress(null, { protocol: 'http:', host: 'localhost:8000' })).toBe('ws://localhost:8000/console');
});
