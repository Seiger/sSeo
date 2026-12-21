const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const script = readFileSync(join(__dirname, '../../js/main.js'), 'utf8');
const view = readFileSync(join(__dirname, '../../views/redirectsTab.blade.php'), 'utf8');

// Native request/URL types, inert DOM, and a recording fetch double. No network.
function context(token = 'current-token', response = null) {
    const calls = [];
    const errors = [];
    const sandbox = vm.createContext({
        URL, Headers, FormData,
        window: {location: {href: 'https://example.test/admin/index.php', origin: 'https://example.test'}, addEventListener() {}},
        document: {
            baseURI: 'https://example.test/admin/',
            addEventListener() {},
            querySelector: () => token === null ? null : {content: token},
        },
        console: {error: (...args) => errors.push(args)},
        fetch: async (...args) => {
            calls.push(args);
            if (response instanceof Error) throw response;
            return response ?? {ok: true, json: async () => ({success: true})};
        },
    });
    vm.runInContext(script, sandbox, {filename: 'js/main.js', timeout: 1000});
    return {api: sandbox.window.sSeo.callApi, calls, errors, sandbox};
}

for (const method of ['POST', 'DELETE', 'PUT', 'PATCH', 'post']) {
    test(method + ' sends the current token and the actual accumulated headers', async () => {
        const {api, calls} = context();
        const form = new FormData();
        form.append('id', '42');
        const result = await api('/sseo/aredirect?a=123', form, method, 'json', {
            'X-Custom': 'retained', 'x-csrf-token': 'caller-stale-token',
        });
        assert.equal(result.success, true);
        assert.equal(calls.length, 1);
        const [url, options] = calls[0];
        assert.equal(url, 'https://example.test/sseo/aredirect?a=123');
        assert.equal(options.method, method.toUpperCase());
        assert.equal(options.headers.get('X-CSRF-TOKEN'), 'current-token');
        assert.equal(options.headers.get('X-Requested-With'), 'XMLHttpRequest');
        assert.equal(options.headers.get('X-Custom'), 'retained');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.mode, 'same-origin');
        assert.equal(options.redirect, 'error');
        assert.equal(options.cache, 'no-store');
        if (method.toUpperCase() === 'POST') {
            assert.equal(options.body, form);
            assert.equal(options.headers.has('Content-Type'), false);
        } else {
            assert.equal(options.body, '{"id":"42"}');
            assert.equal(options.headers.get('Content-Type'), 'application/json');
        }
        assert.equal(form.has('_token'), false, 'Do not mutate or persist the page credential in caller data.');
    });
}

for (const token of [null, '', undefined, 12]) {
    test('missing or malformed page token refuses before fetch: ' + String(token), async () => {
        const {api, calls, errors} = context(token === undefined ? null : token);
        assert.equal(await api('/sseo/aredirect', new FormData()), null);
        assert.equal(calls.length, 0);
        assert.equal(errors.length, 1);
    });
}

for (const url of ['https://other.test/sseo/aredirect', '//other.test/sseo/aredirect',
    'http://example.test/sseo/aredirect', 'https://example.test:444/sseo/aredirect', 'data:text/plain,fixture']) {
    test('page credential is never sent to another origin: ' + url, async () => {
        const {api, calls} = context();
        assert.equal(await api(url, new FormData()), null);
        assert.equal(calls.length, 0);
    });
}

for (const method of ['GET', 'HEAD', 'OPTIONS']) {
    test(method + ' navigation needs no mutation token', async () => {
        const {api, calls} = context(null);
        await api('sseo/list', null, method);
        assert.equal(calls[0][0], 'https://example.test/admin/sseo/list');
        assert.equal(calls[0][1].headers.has('X-CSRF-TOKEN'), false);
    });
}

test('JSON DELETE preserves ID data and caller encoding', async () => {
    const {api, calls} = context();
    await api('/sseo/dredirect', '{"id":"42"}', 'DELETE', 'json', new Headers({'Content-Type': 'application/json'}));
    assert.equal(calls[0][1].body, '{"id":"42"}');
    assert.equal(calls[0][1].headers.get('Content-Type'), 'application/json');
});

test('CSRF rejection carries the core message and never retries the mutation', async () => {
    const {api, calls} = context('stale-token', {
        ok: false, status: 403, headers: new Headers({'Content-Type': 'application/json; charset=UTF-8'}),
        json: async () => ({error: 'CSRF token mismatch', code: 'csrf_token_mismatch', message: 'Reload <page> & retry'}),
    });
    const result = await api('/sseo/aredirect', new FormData());
    assert.equal(result.success, false);
    assert.equal(result.message, 'Reload <page> & retry');
    assert.equal(calls.length, 1);
});

for (const response of [new Error('offline'),
    {ok: false, status: 403, headers: new Headers({'Content-Type': 'text/html'})},
    {ok: false, status: 403, headers: new Headers({'Content-Type': 'application/json'}), json: async () => {throw new Error('invalid JSON');}}]) {
    test('transport or non-JSON rejection returns safely without replay', async () => {
        const {api, calls} = context('token', response);
        assert.equal(await api('/sseo/aredirect', new FormData()), null);
        assert.equal(calls.length, 1);
    });
}

test('both redirect UI error branches handle a null result as escaped text', () => {
    const {sandbox} = context();
    const messages = [];
    sandbox.response = null;
    sandbox.evo = {lang: {error_internet_connection: '<Offline>'}};
    sandbox.alertify = {error: message => messages.push(message)};
    const statements = [...view.matchAll(/alertify\.error\(window\.sSeo\.escapeHtml\(response\?\.message \?\? evo\.lang\.error_internet_connection\)\);/g)];
    assert.equal(statements.length, 2);
    for (const [statement] of statements) vm.runInContext(statement, sandbox);
    assert.deepEqual(messages, ['&lt;Offline&gt;', '&lt;Offline&gt;']);
});
