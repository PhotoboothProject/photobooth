const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function createHarness(wsConfig = {}, fetchHandler = null) {
    const elements = new Map();
    const docListeners = new Map();
    const timers = [];
    const focusCalls = [];
    const fetchCalls = [];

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
            querySelectorAll: () => []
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
    const document = {
        activeElement: null,
        body,
        createElement: (tag) => makeEl(tag),
        getElementById: (id) => elements.get(id) || null,
        querySelector: (sel) => {
            if (sel === '#ws-modal-backdrop .ws-modal-inner') return dialogEl;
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

    return { api, elements, docListeners, bodyEl, titleEl, rotaryCalls, fetchCalls, focusCalls };
}

test('open/close toggles modal--show, isOpen, and rotaryController focus', async () => {
    const h = createHarness();
    assert.equal(h.api.isOpen(), false);

    h.api.open('photo_1.jpg');
    assert.equal(h.api.isOpen(), true);
    const backdrop = h.elements.get('ws-modal-backdrop');
    assert.equal(backdrop.classList.contains('modal--show'), true);
    assert.equal(h.rotaryCalls[0], '#ws-modal-backdrop');

    h.api.close();
    assert.equal(h.api.isOpen(), false);
    assert.equal(backdrop.classList.contains('modal--show'), false);
    assert.equal(h.rotaryCalls[1], '.stage--active');
});

test('Escape closes modal when idle but stays open during active transfer', async () => {
    let transferActive = true;
    const h = createHarness({}, async (url) => ({
        ok: true,
        status: 200,
        text: async () =>
            JSON.stringify({
                ok: true,
                discovering: false,
                transfer: {
                    active: transferActive,
                    file: 'photo_1.jpg',
                    status: 'sending',
                    protocol: 'quickshare',
                    generation: 1
                }
            })
    }));

    h.api.open('photo_1.jpg');
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(h.api.isTransferActive(), true);

    const keyEv = {
        key: 'Escape',
        preventDefault: () => {},
        stopPropagation: () => {}
    };
    h.docListeners.get('keydown').forEach((fn) => fn(keyEv));
    assert.equal(h.api.isOpen(), true);

    transferActive = false;
    h.api.close();
    assert.equal(h.api.isOpen(), false);
});

test('custom modal_title is assigned as plain text without HTML execution', () => {
    const payload = '<img src=x onerror=alert(1)>';
    const h = createHarness({ modal_title: payload });
    h.api.open('photo_1.jpg');
    assert.equal(h.titleEl.textContent, payload);
});

test('cancelled transfer does not trigger automatic ble_fallback send', async () => {
    const h = createHarness({ quickshare_enabled: true, airdrop_enabled: false, ble_compress: 'on_demand' }, async (url) => {
        if (url.includes('action=state')) {
            return {
                ok: true,
                status: 200,
                text: async () =>
                    JSON.stringify({
                        ok: true,
                        discovering: true,
                        endpoints: [],
                        transfer: {
                            active: false,
                            file: 'photo_1.jpg',
                            status: 'cancelled',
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
    await new Promise((r) => setTimeout(r, 20));
    const sendCalls = h.fetchCalls.filter((c) => c.url.includes('action=send'));
    assert.equal(sendCalls.length, 0);
    h.api.close();
});
