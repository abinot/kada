let stopUpdates = () => {};

function watchBackups(section) {
    const abort = new AbortController();
    let timer;
    async function check() {
        try {
            if (document.hidden || section.querySelector('details[open]')) return;
            const response = await fetch(location.href, { cache: 'no-store', signal: abort.signal });
            if (!response.ok || response.redirected) return abort.abort();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = page.querySelector('[data-backup-operations]');
            if (!next || abort.signal.aborted) return abort.abort();
            section.replaceWith(next);
            section = next;
        } catch {
            // Keep the manual refresh link usable through connection failures.
        } finally {
            if (!abort.signal.aborted && section.hasAttribute('data-backup-pending')) {
                timer = setTimeout(check, 5000);
            }
        }
    }
    timer = setTimeout(check, 3500);
    return () => {
        clearTimeout(timer);
        abort.abort();
    };
}

function watchProject(endpoint) {
    const abort = new AbortController();
    let socket, revision, pollTimer, reconnectTimer, heartbeat, syncTimer;
    let checking = false;
    let subscribed = false;
    let retry = 1000;
    let interval = 25000;

    function stop() {
        abort.abort();
        for (const timer of [pollTimer, reconnectTimer, heartbeat, syncTimer]) clearTimeout(timer);
        socket?.close();
    }

    async function request(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            signal: AbortSignal.any ? AbortSignal.any([abort.signal, AbortSignal.timeout(10000)]) : abort.signal,
            cache: 'no-store', mode: 'same-origin', redirect: 'error',
            headers: { Accept: 'application/json', ...options.headers },
        });
        if ([401, 403, 404, 419].includes(response.status)) stop();
        if (!response.ok) throw new Error('Realtime request failed');
        return response.json();
    }

    function scheduleSync() {
        clearTimeout(syncTimer);
        syncTimer = setTimeout(check, 250);
    }

    function connect(config) {
        if (socket || reconnectTimer || !window.WebSocket || abort.signal.aborted) return;
        const ws = socket = new WebSocket(config.url);
        const send = (event, data = {}) => ws.send(JSON.stringify({ event, data }));
        let idle = 30000;
        heartbeat = setTimeout(() => ws.close(), 12000);

        ws.onmessage = async ({ data }) => {
            if (ws !== socket || abort.signal.aborted) return;
            try {
                const message = JSON.parse(data);
                if (message.event === 'pusher:connection_established') {
                    const hello = typeof message.data === 'string' ? JSON.parse(message.data) : message.data;
                    idle = Math.max(5000, (hello.activity_timeout || 30) * 800);
                    const csrf = document.querySelector('script[data-csrf]')?.dataset.csrf
                        || document.querySelector('meta[name="csrf-token"]')?.content;
                    const headers = csrf ? { 'X-CSRF-TOKEN': csrf } : {
                        'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/)?.[1] || ''),
                    };
                    const { auth } = await request(config.auth, {
                        method: 'POST', headers,
                        body: new URLSearchParams({ socket_id: hello.socket_id, channel_name: config.channel }),
                    });
                    if (ws !== socket || ws.readyState !== WebSocket.OPEN) return;
                    send('pusher:subscribe', { channel: config.channel, auth });
                } else if (message.event === 'pusher:ping') {
                    send('pusher:pong');
                } else if (message.event === 'pusher:error') {
                    return ws.close();
                } else if (message.channel === config.channel) {
                    if (message.event === 'pusher_internal:subscription_succeeded') {
                        subscribed = true;
                        retry = 1000;
                        scheduleSync();
                    } else if (subscribed && message.event === 'kada.project.changed') {
                        scheduleSync();
                    }
                }
                clearTimeout(heartbeat);
                heartbeat = setTimeout(() => {
                    if (ws.readyState === WebSocket.OPEN) send('pusher:ping');
                    heartbeat = setTimeout(() => ws.close(), 10000);
                }, idle);
            } catch {
                ws.close();
            }
        };
        ws.onclose = () => {
            if (abort.signal.aborted || ws !== socket) return;
            clearTimeout(heartbeat);
            socket = null;
            subscribed = false;
            reconnectTimer = setTimeout(() => {
                reconnectTimer = null;
                check();
            }, retry + Math.random() * 500);
            retry = Math.min(retry * 2, 60000);
            scheduleSync();
        };
    }

    async function check() {
        if (checking || abort.signal.aborted) return;
        checking = true;
        clearTimeout(pollTimer);
        try {
            if (document.hidden) return;
            const state = await request(endpoint);
            if (abort.signal.aborted) return;
            interval = state.poll * 1000;
            if (revision !== undefined && state.revision !== revision) {
                if (document.querySelector('dialog[open]') || document.activeElement?.matches('input, textarea, select, [contenteditable]')) {
                    interval = 3000;
                    return;
                }
                const root = document.querySelector('main [wire\\:id]');
                const discussion = root?.querySelector('[data-test="record-discussion"]')?.closest('[wire\\:id]');
                const ids = new Set([root, discussion].filter(Boolean).map(el => el.getAttribute('wire:id')));
                await Promise.all([...ids].map(id => window.Livewire?.find(id)?.$refresh()));
            }
            revision = state.revision;
            if (state.socket) connect(state.socket);
            else socket?.close();
            if (subscribed) interval = Math.max(interval, 60000);
        } catch {
            // Polling also reconciles missed WebSocket updates after a reconnect.
        } finally {
            checking = false;
            if (!abort.signal.aborted) pollTimer = setTimeout(check, interval);
        }
    }

    document.addEventListener('visibilitychange', check, { signal: abort.signal });
    window.addEventListener('online', check, { signal: abort.signal });
    check();
    return stop;
}

function startUpdates() {
    stopUpdates();
    const pending = document.querySelector('[data-backup-pending]');
    if (pending) {
        stopUpdates = watchBackups(pending);
        return;
    }
    const match = location.pathname.match(/^(.*\/[\da-f-]{36}\/b\/[\da-f-]{36})(?:\/y(?:\/[\da-f-]{36})?)?\/?$/i);
    if (match) stopUpdates = watchProject(`${match[1]}/realtime`);
}

document.addEventListener('livewire:navigating', () => stopUpdates());
document.addEventListener('livewire:navigated', startUpdates);
window.addEventListener('pagehide', () => stopUpdates());
window.addEventListener('pageshow', startUpdates);
