'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const runtime = fs.readFileSync(path.join(__dirname, '../../public/js/pwa-runtime.js'), 'utf8').replace(/\r\n/g, '\n');
const slice = (from, to) => runtime.slice(runtime.indexOf(from), runtime.indexOf(to));

function render(snapshot) {
    const parts = {
        '[data-update-installed]': { textContent: '' },
        '[data-update-installed-date]': { textContent: ' · Dec 28, 2026' },
        '[data-update-latest]': { textContent: '' },
        '[data-update-latest-date]': { textContent: ' · Dec 28, 2026' },
    };
    const context = vm.createContext({
        DOC_INSTALLED_VER: '9.1.300',
        document: { querySelectorAll: () => [{ querySelector: (selector) => parts[selector] || null }] },
    });
    vm.runInContext(slice('    /** \'2026-12-29\' as', '    function syncSettingsWidgets(')
        + slice('    function syncSettingsWidgets(', '    function releaseKey(').split('\n    }\n')[0] + '\n    }', context);
    context.syncSettingsWidgets({ status: 'up_to_date', ...snapshot });
    return Object.values(parts).map((part) => part.textContent);
}

test('the card shows the app version and the new version with their own dates', () => {
    assert.deepEqual(render({ installedVersion: 'v9.1.300', latestVersion: '9.1.301', releaseDate: '2026-12-29' }),
        ['v9.1.300', ' · Dec 28, 2026', 'v9.1.301', ' · Dec 29, 2026']);
});

test('Android and desktop numbers stay out of the card', () => {
    for (const platform of ['android', 'desktop']) {
        const shown = render({ platform, installedVersion: '9.1.300', nativeVersion: '9.1.28', nativeVersionCode: 20945, latestVersion: '9.1.300', latestNativeVersion: '9.1.28', releaseDate: '2026-12-28' });
        assert.deepEqual(shown, ['v9.1.300', ' · Dec 28, 2026', 'v9.1.300', ' · Dec 28, 2026']);
    }
});

test('the date from the page stays when a check returns none', () => {
    assert.equal(render({ installedVersion: '9.1.300', latestVersion: '9.1.300', releaseDate: '' })[3], ' · Dec 28, 2026');
});
