const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function flushMicrotasks(turns = 20) {
    let p = Promise.resolve();
    for (let i = 0; i < turns; i += 1) {
        p = p.then(() => {});
    }
    return p;
}

function createHarness(wsConfig = {}, fetchHandler = null) {
    const elements = new Map();
    const docListeners = new Map();
    const timers = [];
    const focusCalls = [];
    const fetchCalls = [];
    let deviceCards = [];

    function makeEl(tag, id = '') {
        const classes = new Set();
        const attrs = new Map();
        const listeners = new Map();
        const el = {
            tagName: tag.toUpperCase(),
            id,
            style: {},
            dataset: {},
            hidden: false,
            textContent: '',
            innerHTML: '',
            src: '',
            paused: true,
            muted: false,
            defaultMuted: false,
            children: [],
            classList: {
                add: (...names) => names.forEach((n) => classes.add(n)),
                remove: (...names) => names.forEach((n) => classes.delete(n)),
                toggle: (n, force) => {
                    const next = force === undefined ? !classes.has(n) : Boolean(force);
                    if (next) classes.add(n);
                    else classes.delete(n);
                    return next;
                },
                contains: (n) => classes.has(n)
            },
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => (attrs.has(k) ? attrs.get(k) : null),
            addEventListener: (ev, fn) => {
                if (!listeners.has(ev)) listeners.set(ev, []);
                listeners.get(ev).push(fn);
            },
            dispatchEvent: (ev) => {
                (listeners.get(ev.type) || []).forEach((fn) => fn(ev));
            },
            click: () => {
                (listeners.get('click') || []).forEach((fn) => fn({ target: el }));
            },
            appendChild: (child) => {
                el.children.push(child);
                if (child.id) elements.set(child.id, child);
                return child;
            },
            contains: (other) => other === el || el.children.includes(other),
            focus: () => {
                document.activeElement = el;
                focusCalls.push(el.id || el.className || el.tagName);
            },
            load: () => {},
            pause: () => {
                el.paused = true;
            },
            play: () => {
                el.paused = false;
                return Promise.resolve();
            },
            querySelector: (sel) => {
                if (sel === '#ws-guide-video') return videoEl;
                if (sel === '#ws-modal-title') return titleEl;
                if (sel === '#ws-thumb') return thumbEl;
                if (sel === '#ws-filename-label') return nameEl;
                if (sel === '#ws-body') return bodyEl;
                if (sel === '#ws-buttonbar') return barEl;
                if (sel === '#ws-guide-pane') return guidePane;
                if (sel === '#ws-guide-caption') return guideCaption;
                if (sel === '#ws-stage-layout') return layoutEl;
                if (sel === '.ws-modal-inner' || sel === '#ws-modal-backdrop .ws-modal-inner') return dialogEl;
                return null;
            },
            querySelectorAll: (sel) => {
                if (sel === '.ws-device-card') {
                    deviceCards = [];
                    const re = /data-ws-proto="([^"]*)"\s+data-ws-target-id="([^"]*)"\s+data-ws-target-name="([^"]*)"/g;
                    let m;
                    while ((m = re.exec(bodyEl.innerHTML)) !== null) {
                        const card = makeEl('button');
                        card.setAttribute('data-ws-proto', m[1]);
                        card.setAttribute('data-ws-target-id', m[2]);
                        card.setAttribute('data-ws-target-name', m[3]);
                        deviceCards.push(card);
                    }
                    return deviceCards;
                }
                return [];
            }
        };
        if (id) elements.set(id, el);
        return el;
    }

    const bodyEl = makeEl('div', 'ws-body');
    const barEl = makeEl('div', 'ws-buttonbar');
    const titleEl = makeEl('h3', 'ws-modal-title');
    const thumbEl = makeEl('img', 'ws-thumb');
    const nameEl = makeEl('div', 'ws-filename-label');
    const videoEl = makeEl('video', 'ws-guide-video');
    const guidePane = makeEl('div', 'ws-guide-pane');
    const guideCaption = makeEl('div', 'ws-guide-caption');
    const layoutEl = makeEl('div', 'ws-stage-layout');
    const dialogEl = makeEl('div', 'ws-modal-inner');

    const body = makeEl('body');
    let pswpOpen = false;
    const document = {
        activeElement: null,
        body,
        createElement: (tag) => makeEl(tag),
        getElementById: (id) => elements.get(id) || null,
        querySelector: (sel) => {
            if (sel === '#ws-modal-backdrop .ws-modal-inner') return dialogEl;
            if (sel === '.pswp.pswp--open') return pswpOpen ? {} : null;
            return null;
        },
        addEventListener: (ev, fn) => {
            if (!docListeners.has(ev)) docListeners.set(ev, []);
            docListeners.get(ev).push(fn);
        },
        dispatchEvent: (ev) => {
            (docListeners.get(ev.type) || []).forEach((fn) => fn(ev));
        }
    };

    const rotaryCalls = [];
    const windowObj = {
        location: { pathname: '/' },
        innerWidth: 1024,
        matchMedia: () => ({ matches: false }),
        setTimeout: (fn) => {
            const id = timers.length + 1;
            timers.push({ id, fn, cleared: false });
            return id;
        },
        clearTimeout: (id) => {
            const t = timers.find((x) => x.id === id);
            if (t) t.cleared = true;
        }
    };

    const sandbox = {
        window: windowObj,
        document,
        HTMLElement: class HTMLElement {},
        Event: class Event {
            constructor(type) {
                this.type = type;
            }
        },
        AbortController: globalThis.AbortController,
        URLSearchParams: globalThis.URLSearchParams,
        Date,
        Promise,
        Object,
        Array,
        String,
        Number,
        Boolean,
        JSON,
        encodeURIComponent,
        config: {
            wireless_share: Object.assign(
                {
                    enabled: true,
                    quickshare_enabled: true,
                    airdrop_enabled: true,
                    show_guide_video: false,
                    ble_compress: 'on_demand'
                },
                wsConfig
            )
        },
        csrf: { key: 'csrf', token: 'tok-123' },
        environment: {
            baseUrl: '',
            publicFolders: { api: 'api', thumbs: 'data/thumbs', images: 'data/images' }
        },
        photoboothTools: {
            translations: {},
            console: { logDev: () => {} }
        },
        rotaryController: {
            focusSet: (sel) => rotaryCalls.push(sel)
        },
        fetch: async (url, init) => {
            fetchCalls.push({ url, init });
            if (fetchHandler) return fetchHandler(url, init);
            return {
                ok: true,
                status: 200,
                text: async () => JSON.stringify({ ok: true, discovering: true, endpoints: [], transfer: null })
            };
        }
    };

    const code = fs.readFileSync(path.resolve(__dirname, '../../assets/js/wireless-share.js'), 'utf8');
    const context = vm.createContext(sandbox);
    const api = vm.runInContext(code + '\nphotoboothWirelessShare;', context);

    return {
        api,
        elements,
        docListeners,
        timers,
        bodyEl,
        titleEl,
        rotaryCalls,
        fetchCalls,
        focusCalls,
        getDeviceCards: () => deviceCards,
        setPswpOpen: (val) => {
            pswpOpen = val;
        },
        runNextTimer: () => {
            const next = timers.find((t) => !t.cleared);
            if (!next) return false;
            next.cleared = true;
            next.fn();
            return true;
        }
    };
}

test('open/close toggles isOpen, omits modal--show, and restores rotary focus to pswp or stage', () => {
    const h = createHarness();
    assert.equal(h.api.isOpen(), false);

    h.api.open('photo_1.jpg');
    assert.equal(h.api.isOpen(), true);
    const backdrop = h.elements.get('ws-modal-backdrop');
    assert.equal(backdrop.classList.contains('modal--show'), false);
    assert.equal(h.rotaryCalls[0], '#ws-modal-backdrop');

    h.setPswpOpen(true);
    h.api.close();
    assert.equal(h.api.isOpen(), false);
    assert.equal(h.rotaryCalls[1], '.pswp');
});

test('Escape stays open during active transfer and closes when transfer becomes idle', async () => {
    let transferActive = true;
    const h = createHarness({}, async () => ({
        ok: true,
        status: 200,
        text: async () =>
            JSON.stringify({
                ok: true,
                discovering: false,
                transfer: {
                    active: transferActive,
                    file: 'photo_1.jpg',
                    status: transferActive ? 'sending' : 'idle',
                    protocol: 'quickshare',
                    generation: 1
                }
            })
    }));

    const keyEv = { key: 'Escape', preventDefault: () => {}, stopPropagation: () => {} };
    h.api.open('photo_1.jpg');
    await flushMicrotasks();
    assert.equal(h.api.isTransferActive(), true);

    h.docListeners.get('keydown').forEach((fn) => fn(keyEv));
    assert.equal(h.api.isOpen(), true);

    transferActive = false;
    assert.equal(h.runNextTimer(), true);
    await flushMicrotasks();
    assert.equal(h.api.isTransferActive(), false);

    h.docListeners.get('keydown').forEach((fn) => fn(keyEv));
    assert.equal(h.api.isOpen(), false);
});

test('custom modal_title and android_hint are escaped without raw HTML', async () => {
    const payload = '<img src=x onerror=alert(1)>';
    const h = createHarness({
        quickshare_enabled: true,
        airdrop_enabled: false,
        modal_title: payload,
        android_hint: payload
    });
    h.api.open('photo_1.jpg');
    await flushMicrotasks();
    assert.equal(h.titleEl.textContent, payload);
    assert.equal(h.bodyEl.innerHTML.includes('<img'), false);
    assert.equal(h.bodyEl.innerHTML.includes('&lt;img'), true);
});

test('cancelled user send does not trigger ble_fallback, but error send triggers it once', async () => {
    let status = 'idle';
    const h = createHarness({ quickshare_enabled: true, airdrop_enabled: false, ble_compress: 'on_demand' }, async (url) => {
        if (url.includes('action=state')) {
            return {
                ok: true,
                status: 200,
                text: async () =>
                    JSON.stringify({
                        ok: true,
                        discovering: true,
                        endpoints: [{ id: 'ep-1', name: 'Pixel 9' }],
                        transfer:
                            status === 'idle'
                                ? null
                                : {
                                      active: false,
                                      file: 'photo_1.jpg',
                                      status,
                                      protocol: 'quickshare',
                                      ack_bytes: 0,
                                      total_bytes: 2000000,
                                      target_id: 'ep-1',
                                      generation: 3
                                  }
                    })
            };
        }
        return { ok: true, status: 200, text: async () => JSON.stringify({ ok: true }) };
    });

    h.api.open('photo_1.jpg');
    await flushMicrotasks();

    // User initiates send by clicking device card
    h.getDeviceCards()[0].click();
    await flushMicrotasks();
    assert.equal(h.fetchCalls.filter((c) => c.url.includes('action=send')).length, 1);

    // Cancelled must NOT trigger ble_fallback
    status = 'cancelled';
    h.runNextTimer();
    await flushMicrotasks();
    assert.equal(h.fetchCalls.filter((c) => c.url.includes('action=send')).length, 1);

    // Error with ack_bytes=0 and > 950KB MUST trigger ble_fallback once
    status = 'error';
    h.runNextTimer();
    await flushMicrotasks();
    const sendCalls = h.fetchCalls.filter((c) => c.url.includes('action=send'));
    assert.equal(sendCalls.length, 2);
    assert.equal(JSON.parse(sendCalls[1].init.body).ble_fallback, true);

    h.api.close();
});

test('overlapping poll during send coalesces instead of aborting active state request', async () => {
    let releaseFirstState;
    let stateCalls = 0;
    let aborted = 0;
    const h = createHarness({ quickshare_enabled: true, airdrop_enabled: false }, (url, init) => {
        if (url.includes('action=state')) {
            stateCalls += 1;
            const callNo = stateCalls;
            if (init && init.signal) {
                init.signal.addEventListener('abort', () => {
                    aborted += 1;
                });
            }
            if (callNo === 1) {
                return new Promise((resolve) => {
                    releaseFirstState = () =>
                        resolve({
                            ok: true,
                            status: 200,
                            text: async () =>
                                JSON.stringify({
                                    ok: true,
                                    discovering: true,
                                    endpoints: [{ id: 'ep-1', name: 'Pixel 9' }],
                                    transfer: null
                                })
                        });
                });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                text: async () =>
                    JSON.stringify({
                        ok: true,
                        discovering: true,
                        endpoints: [{ id: 'ep-1', name: 'Pixel 9' }],
                        transfer: null
                    })
            });
        }
        return Promise.resolve({ ok: true, status: 200, text: async () => JSON.stringify({ ok: true }) });
    });

    h.api.open('photo_1.jpg');
    await flushMicrotasks();
    assert.equal(stateCalls, 1);
    assert.equal(aborted, 0);

    // First state poll is still in flight; finishing discovery_start triggers pollOnce()
    // which must coalesce (pollPending) instead of aborting call 1.
    releaseFirstState();
    await flushMicrotasks();
    assert.equal(aborted, 0);
    assert.equal(stateCalls >= 1, true);
    h.api.close();
});
