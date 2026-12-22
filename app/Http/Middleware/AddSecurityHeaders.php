<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells browsers what the pages of this app may do, as a second barrier should somebody get a script into one.
 */
class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Vite, Livewire and Flux put it on their scripts
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $response->headers->set('Referrer-Policy', 'same-origin');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        // Horizon's own pages have scripts without the nonce, and are only for administrators
        if (! $request->is(config('horizon.path'), config('horizon.path').'/*')) {
            $response->headers->set(
                config('app.csp_enforced') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only',
                $this->policy($nonce),
            );
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        $directives = [
            "default-src 'self'",
            // Alpine evaluates the expressions in the pages, and some browsers decode the audio with WebAssembly
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            'connect-src '.implode(' ', ["'self'", ...$this->relay()]),
            "worker-src 'self' blob:",
            "media-src 'self' blob: mediastream:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];

        return implode('; ', $directives);
    }

    /**
     * Where the console's WebSocket goes. Older browsers don't take 'self' for that.
     *
     * @return list<string>
     */
    private function relay(): array
    {
        $url = parse_url((string) (config('relay.public_url') ?: config('app.url')));

        if (! isset($url['host'])) {
            return [];
        }

        $scheme = in_array($url['scheme'] ?? '', ['https', 'wss'], true) ? 'wss' : 'ws';

        return [$scheme.'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '')];
    }
}
