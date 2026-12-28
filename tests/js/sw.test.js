import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

/**
 * Run public/sw.js in a sandbox that stands in for a service worker.
 *
 * @param {{fetchImpl?: Function, cached?: object}} options `fetchImpl` replaces
 *        the network; by default every request is answered 200. `cached` maps a
 *        path to the Response the cache holds for it.
 * @returns {{listeners: object, calls: {databaseOpens: number}}} the event
 *          listeners the worker registered, by event name, and a count of
 *          how often it opened IndexedDB.
 */
function loadServiceWorker({ fetchImpl, cached } = {}) {
    const listeners = {};
    const calls = { databaseOpens: 0 };
    const sandbox = {
        URL,
        Response,
        Promise,
        console,
        indexedDB: {
            open: () => {
                calls.databaseOpens += 1;
                throw new Error('no IndexedDB in this sandbox');
            },
        },
        caches: {
            match: async (request) => cached?.[new URL(request.url).pathname],
            open: async () => ({ put: async () => undefined, addAll: async () => undefined }),
            keys: async () => [],
            delete: async () => true,
        },
        fetch: fetchImpl ?? (async () => new Response('ok', { status: 200 })),
    };
    sandbox.self = {
        location: { origin: 'https://doc.test' },
        addEventListener: (type, fn) => {
            listeners[type] = fn;
        },
        skipWaiting: () => {},
        clients: { claim: async () => {} },
        registration: {},
    };

    vm.runInNewContext(readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8'), sandbox);

    return { listeners, calls };
}

function fetchEvent(method, path, mode = 'cors') {
    const event = {
        responded: false,
        response: null,
        request: {
            method,
            mode,
            url: `https://doc.test${path}`,
            clone() {
                return this;
            },
            text: async () => '{}',
        },
        respondWith(promise) {
            event.responded = true;
            event.response = Promise.resolve(promise);
            event.response.catch(() => {});
        },
    };

    return event;
}

test('the sync poll is not intercepted', () => {
    const event = fetchEvent('POST', '/documents/abc/sync');
    loadServiceWorker().listeners.fetch(event);

    assert.equal(event.responded, false);
});

test('the unload beacon is not intercepted', () => {
    const event = fetchEvent('POST', '/documents/abc/autosave');
    loadServiceWorker().listeners.fetch(event);

    assert.equal(event.responded, false);
});

test('an offline Livewire POST fails as a network error, and nothing is queued for later', async () => {
    const worker = loadServiceWorker({
        fetchImpl: async () => {
            throw new TypeError('Failed to fetch');
        },
    });
    const event = fetchEvent('POST', '/livewire/update');
    worker.listeners.fetch(event);

    assert.equal(event.responded, true);

    // A network error, which makes the page's own fetch() reject - not a
    // made-up 200 that Livewire then chokes on.
    const response = await event.response;
    assert.equal(response.type, 'error');

    // Nothing was stored for a later replay, and nothing listens for one.
    assert.equal(worker.calls.databaseOpens, 0);
    assert.equal(worker.listeners.sync, undefined);
});

test('a POST navigation (a form post such as logout) is not intercepted', () => {
    const event = fetchEvent('POST', '/logout', 'navigate');
    loadServiceWorker().listeners.fetch(event);

    assert.equal(event.responded, false);
});

test('a static asset is still served through the cache', () => {
    const event = fetchEvent('GET', '/build/assets/app-abc.js');
    loadServiceWorker().listeners.fetch(event);

    assert.equal(event.responded, true);
});

test('a page navigation still gets the network-first handler with its offline fallback', () => {
    const event = fetchEvent('GET', '/documents', 'navigate');
    loadServiceWorker().listeners.fetch(event);

    assert.equal(event.responded, true);
});

test('a hashed build file is answered from the cache without going to the network', async () => {
    let fetched = 0;
    const event = fetchEvent('GET', '/build/assets/app-abc.css');
    loadServiceWorker({
        cached: { '/build/assets/app-abc.css': new Response('cached', { status: 200 }) },
        fetchImpl: async () => {
            fetched += 1;
            return new Response('network', { status: 200 });
        },
    }).listeners.fetch(event);

    assert.equal(await (await event.response).text(), 'cached');
    assert.equal(fetched, 0);
});

test('an unhashed file such as the shared Dot UI stylesheet comes from the network even when an old copy is cached', async () => {
    const event = fetchEvent('GET', '/dot-ui/css/dot-ui.min.css');
    loadServiceWorker({
        cached: { '/dot-ui/css/dot-ui.min.css': new Response('old', { status: 200 }) },
        fetchImpl: async () => new Response('new', { status: 200 }),
    }).listeners.fetch(event);

    assert.equal(await (await event.response).text(), 'new');
});

test('offline, an unhashed file falls back to the cached copy', async () => {
    const event = fetchEvent('GET', '/dot-ui/css/dot-ui.min.css');
    loadServiceWorker({
        cached: { '/dot-ui/css/dot-ui.min.css': new Response('old', { status: 200 }) },
        fetchImpl: async () => {
            throw new TypeError('offline');
        },
    }).listeners.fetch(event);

    assert.equal(await (await event.response).text(), 'old');
});

test('the cache name moved on, so activating the worker deletes the cache that held stale copies', () => {
    const source = readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8');
    assert.match(source, /const CACHE_NAME = 'dotdocs-v2';/);
});
