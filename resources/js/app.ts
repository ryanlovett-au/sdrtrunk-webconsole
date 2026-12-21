import { radioConsole } from './console/page';

// Livewire brings Alpine. The console is part of this file, rather than loaded by its own page, so that it is there
// whichever way the page is reached.
document.addEventListener('alpine:init', () => window.Alpine.data('radioConsole', radioConsole));

declare global {
    interface Window {
        Alpine: { data: (name: string, component: unknown) => void };
    }
}
