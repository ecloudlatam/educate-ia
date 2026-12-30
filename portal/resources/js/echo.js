import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

const runtime = window.__REVERB__ ?? {};
const key = runtime.key || import.meta.env.VITE_REVERB_APP_KEY;

if (key) {
    const scheme = runtime.scheme || import.meta.env.VITE_REVERB_SCHEME || window.location.protocol.replace(':', '');
    const forceTLS = scheme === 'https';
    const wsHost = runtime.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const rawPort = runtime.port ?? import.meta.env.VITE_REVERB_PORT;
    const port = rawPort ? Number(rawPort) : (forceTLS ? 443 : 80);

    window.Pusher = Pusher;
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost,
        wsPort: port,
        wssPort: port,
        forceTLS,
        enabledTransports: ['ws', 'wss'],
    });
}
