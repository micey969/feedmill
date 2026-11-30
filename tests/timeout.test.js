const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'js', 'timeout.js'), 'utf8');

function createPage(respond) {
    let now = 0;
    let tick;
    const listeners = {};
    const countdown = {};
    const error = {};
    const button = { addEventListener(name, callback) { this[name] = callback; } };
    const dialog = {
        open: false,
        style: {},
        setAttribute() {},
        addEventListener() {},
        querySelector(selector) {
            return { '#session-countdown': countdown, '#session-error': error, button }[selector];
        },
        showModal() { this.open = true; },
        close() { this.open = false; }
    };
    const window = {
        feedmillPublicUrl: '/feedmill/public',
        feedmillSessionDeadline: 600000,
        location: { href: '' },
        addEventListener(name, callback) { listeners[name] = callback; },
        setInterval(callback) { tick = callback; }
    };
    const document = {
        body: { appendChild() {} },
        createElement() { return dialog; },
        addEventListener() {}
    };
    const requests = [];
    const fetch = async (url, options) => {
        requests.push(options.method);
        return respond(options.method);
    };
    vm.runInNewContext(script, {
        window, document, fetch,
        Date: { now: () => now },
        AbortController, setTimeout, clearTimeout,
        console: { error() {} }
    });
    return {
        dialog, countdown, error, window, requests, listeners,
        async advance(ms) {
            now += ms;
            tick();
            await new Promise((resolve) => setImmediate(resolve));
        },
        async activity() {
            listeners.mousemove();
            await new Promise((resolve) => setImmediate(resolve));
        },
        async confirm() {
            button.click();
            await new Promise((resolve) => setImmediate(resolve));
        }
    };
}

function response(remainingMs) {
    return { status: 200, ok: true, json: async () => ({ remainingMs }) };
}

test('warns after eight minutes, counts down, and redirects only after server expiry', async () => {
    const page = createPage(() => ({ status: 401, ok: false }));
    await page.advance(479000);
    assert.equal(page.dialog.open, false);
    await page.advance(1000);
    assert.equal(page.dialog.open, true);
    assert.equal(page.countdown.textContent, '2:00');
    await page.advance(1000);
    assert.equal(page.countdown.textContent, '1:59');
    await page.advance(119000);
    assert.deepEqual(page.requests, ['GET']);
    assert.equal(page.window.location.href, '/feedmill/public/login.php?timeout=1');
});

test('only confirmation renews the session and dismisses the warning', async () => {
    const page = createPage(() => response(600000));
    await page.advance(480000);
    await page.activity();
    page.listeners.keydown();
    page.listeners.click();
    page.listeners.scroll();
    await page.advance(1000);
    assert.deepEqual(page.requests, []);
    assert.equal(page.dialog.open, true);
    assert.equal(page.countdown.textContent, '1:59');
    await page.confirm();
    assert.deepEqual(page.requests, ['POST']);
    assert.equal(page.dialog.open, false);
    await page.advance(479000);
    assert.equal(page.dialog.open, false);
    await page.advance(1000);
    assert.equal(page.countdown.textContent, '2:00');
});

test('throttles repeated activity but sends a final renewal', async () => {
    const page = createPage(() => response(600000));
    await page.activity();
    await page.activity();
    assert.deepEqual(page.requests, ['POST']);
    await page.advance(5000);
    assert.deepEqual(page.requests, ['POST', 'POST']);
    await page.advance(5000);
    assert.deepEqual(page.requests, ['POST', 'POST']);
});

test('checks the server before timing out an active session in another tab', async () => {
    const page = createPage(() => response(300000));
    await page.advance(600000);
    assert.deepEqual(page.requests, ['GET']);
    assert.equal(page.window.location.href, '');
    assert.equal(page.dialog.open, true);
});

test('confirmation waits for a pending status check before renewing', async () => {
    let finishStatus;
    const page = createPage((method) => method === 'GET'
        ? new Promise((resolve) => { finishStatus = resolve; })
        : response(600000));
    await page.advance(600000);
    await page.confirm();
    assert.deepEqual(page.requests, ['GET']);
    finishStatus(response(300000));
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(page.requests, ['GET', 'POST']);
    assert.equal(page.dialog.open, false);
});

test('a failed confirmation leaves the warning open', async () => {
    const page = createPage(() => { throw new Error('offline'); });
    await page.advance(480000);
    await page.confirm();
    assert.equal(page.dialog.open, true);
    assert.equal(page.error.hidden, false);
});

test('reports synchronization failures without claiming a successful renewal', async () => {
    const page = createPage(() => { throw new Error('offline'); });
    await page.activity();
    assert.equal(page.dialog.open, true);
    assert.equal(page.error.hidden, false);
    assert.match(page.error.textContent, /Unable to reach the server/);
    await page.advance(600000);
    assert.equal(page.window.location.href, '');
});
