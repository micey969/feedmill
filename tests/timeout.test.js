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
        return respond(options.method, options);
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

test('navigation cancellation does not show a connection error and restored pages resync', async () => {
    const page = createPage((method, options) => {
        if (method === 'GET') return response(600000);
        return new Promise((resolve, reject) => {
            options.signal.addEventListener('abort', () => reject(new Error('aborted')));
        });
    });
    page.listeners.mousemove();
    page.listeners.pagehide();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(page.dialog.open, false);
    assert.notEqual(page.error.hidden, false);
    page.listeners.pageshow({ persisted: true });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(page.requests, ['POST', 'GET']);
    assert.equal(page.dialog.open, false);
});

test('restoring a page before its cancelled request settles still resyncs', async () => {
    let rejectActivity;
    const page = createPage((method) => method === 'POST'
        ? new Promise((resolve, reject) => { rejectActivity = reject; })
        : response(600000));
    page.listeners.mousemove();
    page.listeners.pagehide();
    page.listeners.pageshow({ persisted: true });
    rejectActivity(new Error('aborted'));
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(page.requests, ['POST', 'GET']);
    assert.equal(page.dialog.open, false);
});

const preserveScript = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'js', 'preserve_form_values.js'), 'utf8');

function createLoginPage(savedDraft) {
    const listeners = {};
    const values = new Map(savedDraft ? [['feedmill.failedForm', JSON.stringify(savedDraft)]] : []);
    const sessionStorage = {
        getItem: (key) => values.get(key) || null,
        setItem: (key, value) => values.set(key, value),
        removeItem: (key) => values.delete(key),
    };
    const token = { name: '_csrf_token', type: 'hidden', value: 'fresh-token', closest: () => null };
    const username = {
        name: 'username', type: 'text', value: '', closest: () => null,
        dispatchEvent() {},
    };
    class HTMLFormElement {}
    const form = Object.assign(new HTMLFormElement(), {
        method: 'post',
        action: 'http://localhost/login.php',
        elements: [token, username],
        querySelector: (selector) => selector === 'input[type="password"]' ? {} : null,
        closest: () => null,
    });
    const document = {
        addEventListener: (name, callback) => { listeners[name] = callback; },
        querySelector: (selector) => selector === '[role="alert"]' ? {} : null,
        querySelectorAll: () => [form],
    };
    vm.runInNewContext(preserveScript, {
        window: { location: { href: 'http://localhost/login.php' } },
        document, sessionStorage, HTMLFormElement,
        HTMLSelectElement: class {}, Event: class {},
        URL, console,
    });
    return { listeners, values, token, username, form };
}

test('does not save CSRF tokens in failed form drafts', () => {
    const page = createLoginPage();
    page.username.value = 'miller';
    page.listeners.submit({ target: page.form, defaultPrevented: false });
    const draft = JSON.parse(page.values.get('feedmill.failedForm'));
    assert.deepEqual(draft.fields.map((field) => field.name), ['username']);
});

test('restores login values without replacing a fresh token from an older draft', () => {
    const page = createLoginPage({
        page: 'http://localhost/login.php',
        action: '/login',
        hasPassword: true,
        fields: [
            { name: '_csrf_token', value: 'expired-token', checked: null, row: null },
            { name: 'username', value: 'miller', checked: null, row: null },
        ],
    });
    page.listeners.DOMContentLoaded();
    assert.equal(page.token.value, 'fresh-token');
    assert.equal(page.username.value, 'miller');
    assert.equal(page.values.has('feedmill.failedForm'), false);
});
