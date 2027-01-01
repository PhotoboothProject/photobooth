const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/remotebuzzer-server.js'), 'utf8');
// Exercise the real handlers without starting hardware listeners or writing a PID file.
const handlers = source.slice(source.indexOf('function armTrigger()'), source.indexOf("const http = require('http')"));

function createServer(options = {}) {
    const events = [];
    const ioServer = { engine: { clientsCount: 0 }, emit: (...args) => events.push(args) };
    const defaultConfig = {
        webserver: { ip: '127.0.0.1' },
        remotebuzzer: { usebuttons: true, picturebutton: true, move2usb: 'enabled' },
        picture: { enabled: true },
        commands: { shutdown: 'shutdown -h now', reboot: 'reboot' },
        get_request: { processed: false, server: '' }
    };
    const config = {
        ...defaultConfig,
        ...options.config,
        remotebuzzer: { ...defaultConfig.remotebuzzer, ...options.config?.remotebuzzer },
        commands: { ...defaultConfig.commands, ...options.config?.commands },
        get_request: { ...defaultConfig.get_request, ...options.config?.get_request }
    };
    const context = vm.createContext({
        URL,
        URLSearchParams,
        AbortSignal,
        config,
        ioServer,
        fetch: options.fetch || (async () => ({ ok: true, status: 200, text: async () => 'ok' })),
        execSync: options.execSync || (() => {}),
        log: options.log || (() => {}),
        move2usbAction() {},
        setTimeout: () => 1,
        clearTimeout() {}
    });
    vm.runInContext(
        'let triggerArmed = true, rearmTimer = null, collageInProgress = false; const REARM_TIMEOUT_MS = 60000;\n' +
            handlers +
            '\nthis.requestListener = requestListener;',
        context
    );
    return {
        events,
        ioServer,
        request(url) {
            const response = {};
            response.done = context.requestListener(
                { url },
                {
                    setHeader() {},
                    writeHead(status) {
                        response.status = status;
                    },
                    end(body) {
                        response.body = body;
                    }
                }
            );
            return response;
        },
        async requestAsync(url) {
            const response = this.request(url);
            await response.done;
            return response;
        }
    };
}

test('capture and print reject missing clients without broadcasting', () => {
    const server = createServer();
    for (const action of ['picture', 'collage', 'custom', 'video', 'print']) {
        const response = server.request('/commands/start-' + action);
        assert.equal(response.status, 503);
        assert.match(response.body, /No Photobooth client connected/);
    }
    assert.equal(server.events.length, 0);
});

test('retry after client connects works immediately and preserves busy lock', () => {
    const server = createServer();
    assert.equal(server.request('/commands/start-picture').status, 503);
    assert.equal(server.request('/commands/start-picture').status, 503);
    server.ioServer.engine.clientsCount = 1;
    assert.equal(server.request('/commands/start-picture').body, 'TAKE PHOTO TRIGGERED.');
    assert.equal(server.events.length, 1);
    assert.equal(server.events[0][1], 'start-picture');
    assert.equal(server.request('/commands/start-picture').body, 'ALREADY TRIGGERED AN ACTION');
    assert.equal(server.events.length, 1);
});

test('unrelated endpoints keep their existing response without clients', () => {
    const server = createServer();
    assert.equal(server.request('/unknown').status, 404);
    assert.equal(server.request('/commands/start-move2usb').status, 200);
    assert.equal(server.events.length, 0);
});

test('shutdown and reboot await normalized get_request callback before execSync', async () => {
    const trace = [];
    const server = createServer({
        config: {
            remotebuzzer: { shutdownbutton: true, rebootbutton: true },
            get_request: { processed: true, server: 'http://192.168.1.10:8080///' }
        },
        fetch: async (url, opts) => {
            trace.push(['fetch:start', url, opts.method, Boolean(opts.signal)]);
            await new Promise((resolve) => setImmediate(resolve));
            trace.push(['fetch:done', url]);
            return { ok: true, status: 200, text: async () => 'accepted' };
        },
        execSync: (cmd) => {
            trace.push(['execSync', cmd]);
        }
    });

    const shutdownRes = await server.requestAsync('/commands/shutdown-now');
    assert.equal(shutdownRes.body, 'SHUTTING DOWN');
    const rebootRes = await server.requestAsync('/commands/reboot-now');
    assert.equal(rebootRes.body, 'REBOOTING NOW');

    assert.deepEqual(trace, [
        ['fetch:start', 'http://192.168.1.10:8080/shutdown', 'GET', true],
        ['fetch:done', 'http://192.168.1.10:8080/shutdown'],
        ['execSync', 'sudo shutdown -h now'],
        ['fetch:start', 'http://192.168.1.10:8080/reboot', 'GET', true],
        ['fetch:done', 'http://192.168.1.10:8080/reboot'],
        ['execSync', 'sudo reboot']
    ]);
});

test('shutdown still runs when get_request fails or server URL is invalid', async () => {
    const commands = [];
    let fetchCalls = 0;

    const failingServer = createServer({
        config: {
            remotebuzzer: { shutdownbutton: true },
            get_request: { processed: true, server: 'https://hooks.example.test/booth' }
        },
        fetch: async () => {
            fetchCalls += 1;
            throw new Error('timeout');
        },
        execSync: (cmd) => commands.push(cmd)
    });
    await failingServer.requestAsync('/commands/shutdown-now');
    assert.equal(fetchCalls, 1);

    for (const badServer of ['', '   ', 'not-a-url', 'ftp://192.168.1.10', 'file:///etc/passwd']) {
        const badConfigServer = createServer({
            config: {
                remotebuzzer: { rebootbutton: true },
                get_request: { processed: true, server: badServer }
            },
            fetch: async () => {
                fetchCalls += 1;
                return { ok: true, status: 200, text: async () => '' };
            },
            execSync: (cmd) => commands.push(cmd)
        });
        await badConfigServer.requestAsync('/commands/reboot-now');
    }

    assert.equal(fetchCalls, 1);
    assert.deepEqual(commands, [
        'sudo shutdown -h now',
        'sudo reboot',
        'sudo reboot',
        'sudo reboot',
        'sudo reboot',
        'sudo reboot'
    ]);
});

test('power commands preserve query strings, handle non-2xx/execSync errors, and respect config flags', async () => {
    const trace = [];
    const logs = [];
    const non2xxServer = createServer({
        config: {
            remotebuzzer: { shutdownbutton: true },
            get_request: { processed: true, server: 'https://hooks.example.test/booth/?token=abc' }
        },
        fetch: async (url) => {
            trace.push(['fetch', url]);
            return { ok: false, status: 502, text: async () => 'bad gateway' };
        },
        execSync: (cmd) => {
            trace.push(['execSync', cmd]);
            throw new Error('sudo failed');
        },
        log: (...args) => logs.push(args.join(' '))
    });
    const res = await non2xxServer.requestAsync('/commands/shutdown-now');
    assert.equal(res.body, 'SHUTTING DOWN');
    assert.deepEqual(trace, [
        ['fetch', 'https://hooks.example.test/booth/shutdown?token=abc'],
        ['execSync', 'sudo shutdown -h now']
    ]);
    assert.ok(logs.some((line) => line.includes('HTTP 502 bad gateway')));
    assert.ok(logs.some((line) => line.includes('Power command failed [sudo shutdown -h now]: sudo failed')));

    let disabledFetchCalls = 0;
    const disabledFlagCommands = [];
    const processedFalseServer = createServer({
        config: {
            remotebuzzer: { rebootbutton: true },
            get_request: { processed: false, server: 'https://hooks.example.test/booth' }
        },
        fetch: async () => {
            disabledFetchCalls += 1;
            return { ok: true, status: 200, text: async () => 'ok' };
        },
        execSync: (cmd) => disabledFlagCommands.push(cmd)
    });
    await processedFalseServer.requestAsync('/commands/reboot-now');
    assert.equal(disabledFetchCalls, 0);
    assert.deepEqual(disabledFlagCommands, ['sudo reboot']);

    const disabledBtnCommands = [];
    const disabledBtnServer = createServer({
        config: {
            remotebuzzer: { shutdownbutton: false, rebootbutton: false },
            get_request: { processed: true, server: 'https://hooks.example.test/booth' }
        },
        fetch: async () => {
            disabledFetchCalls += 1;
            return { ok: true, status: 200, text: async () => 'ok' };
        },
        execSync: (cmd) => disabledBtnCommands.push(cmd)
    });
    assert.equal(
        (await disabledBtnServer.requestAsync('/commands/shutdown-now')).body,
        'Please enable Hardware Button support and Shutdown Button!'
    );
    assert.equal(
        (await disabledBtnServer.requestAsync('/commands/reboot-now')).body,
        'Please enable Hardware Button support and Reboot Button!'
    );
    assert.equal(disabledFetchCalls, 0);
    assert.deepEqual(disabledBtnCommands, []);
});

test('parallel power commands return 409 while first callback is pending and release lock afterward', async () => {
    let releaseFetch;
    let fetchCalls = 0;
    const commands = [];
    const server = createServer({
        config: {
            remotebuzzer: { shutdownbutton: true, rebootbutton: true },
            get_request: { processed: true, server: 'https://hooks.example.test/booth' }
        },
        fetch: () => {
            fetchCalls += 1;
            return new Promise((resolve) => {
                releaseFetch = () => resolve({ ok: true, status: 200, text: async () => 'ok' });
            });
        },
        execSync: (cmd) => commands.push(cmd)
    });

    const first = server.request('/commands/shutdown-now');
    assert.equal(first.status, 200);
    assert.equal(first.body, 'SHUTTING DOWN');

    const second = await server.requestAsync('/commands/reboot-now');
    assert.equal(second.status, 409);
    assert.equal(second.body, 'POWER COMMAND ALREADY IN PROGRESS');
    assert.equal(fetchCalls, 1);
    assert.deepEqual(commands, []);

    releaseFetch();
    await first.done;
    assert.deepEqual(commands, ['sudo shutdown -h now']);

    const third = server.request('/commands/reboot-now');
    assert.equal(third.status, 200);
    releaseFetch();
    await third.done;
    assert.equal(fetchCalls, 2);
    assert.deepEqual(commands, ['sudo shutdown -h now', 'sudo reboot']);
});
