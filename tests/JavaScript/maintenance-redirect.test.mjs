import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const maintenanceUrl = 'https://candidate.example.test/candidate-maintenance';
const source = readFileSync(new URL('../../resources/views/filament/components/maintenance-redirect.blade.php', import.meta.url), 'utf8')
    .match(/<script[^>]*>([\s\S]*)<\/script>/)[1]
    .replace("@js(route('candidate-maintenance.show'))", JSON.stringify(maintenanceUrl));

function browser() {
    const listeners = [];
    const errors = [];
    const navigations = [];
    const context = {
        window: { location: { assign: (url) => navigations.push(url) } },
        document: { addEventListener: (event, callback) => listeners.push({ event, callback }) },
        Livewire: { interceptRequest: (callback) => callback({ onError: (handler) => errors.push(handler) }) },
    };
    runInNewContext(source, context);
    for (const { event, callback } of listeners) {
        assert.equal(event, 'livewire:init');
        callback();
    }
    return {
        navigations,
        context,
        listeners,
        fail(status, body) {
            let prevented = false;
            for (const handler of errors) {
                handler({ response: { status }, body, preventDefault: () => { prevented = true; } });
            }
            return prevented;
        },
    };
}

test('an open page navigates once when maintenance blocks concurrent Livewire requests', () => {
    const page = browser();
    const body = JSON.stringify({ maintenance: true, url: maintenanceUrl });
    assert.equal(page.fail(503, body), true);
    assert.equal(page.fail(503, body), true);
    assert.deepEqual(page.navigations, [maintenanceUrl]);
});

test('unrelated server, session and malformed responses keep their normal error handling', () => {
    const page = browser();
    for (const [status, body] of [
        [500, 'Server error'],
        [419, 'Page expired'],
        [503, '<html>Service unavailable</html>'],
        [503, '{}'],
        [503, 'null'],
        [503, JSON.stringify({ maintenance: false, url: maintenanceUrl })],
        [503, JSON.stringify({ maintenance: true, url: 'https://elsewhere.example.test/' })],
    ]) {
        assert.equal(page.fail(status, body), false);
    }
    assert.deepEqual(page.navigations, []);
});

test('rendering the hook again does not add another request handler', () => {
    const page = browser();
    runInNewContext(source, page.context);
    assert.equal(page.listeners.length, 1);
});
