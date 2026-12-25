const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'resources/js/bootstrap.js'), 'utf8');

test('live notifications can open a connection, and only an encrypted one', async () => {
    // Take the real transport setting and let the real library connect with it.
    const transports = JSON.parse(source.match(/enabledTransports:\s*(\[[^\]]*\])/)[1].replaceAll("'", '"'));
    assert.match(source, /forceTLS:\s*true/);

    const opened = [];
    const window = {
        setTimeout, clearTimeout, setInterval, clearInterval, console, crypto: globalThis.crypto,
        WebSocket: class { constructor(url) { opened.push(url); } send() {} close() {} },
        document: { location: { protocol: 'https:' }, body: {}, getElementsByTagName: () => [] },
        navigator: { onLine: true },
        location: { protocol: 'https:' },
        addEventListener() {}, removeEventListener() {},
    };
    window.window = window.self = window;
    vm.runInNewContext(fs.readFileSync(path.join(root, 'node_modules/pusher-js/dist/web/pusher.js'), 'utf8'), window);

    const pusher = new window.Pusher('key', {
        cluster: '', wsHost: 'example.test', wsPort: 443, wssPort: 443, forceTLS: true, enabledTransports: transports,
    });
    await new Promise((resolve) => setTimeout(resolve, 50));
    const { state } = pusher.connection;
    pusher.disconnect();

    assert.notEqual(state, 'failed');
    assert.ok(opened.length > 0, 'no connection was tried');
    assert.ok(opened.every((url) => url.startsWith('wss://')), opened.join());
});
