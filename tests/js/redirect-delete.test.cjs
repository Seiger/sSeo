const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const root = join(__dirname, '..', '..');
const managerScript = readFileSync(join(root, 'js/main.js'), 'utf8');
const rowTemplate = readFileSync(join(root, 'views/partials/redirects/tableRow.blade.php'), 'utf8');
const redirectView = readFileSync(join(root, 'views/redirectsTab.blade.php'), 'utf8');

// Register production listeners without a DOM, timers, fetch, or application startup.
function context() {
    const sandbox = vm.createContext({
        window: {addEventListener() {}},
        document: {addEventListener() {}},
    });
    vm.runInContext(managerScript, sandbox, {filename: 'js/main.js', timeout: 1000});
    return sandbox;
}

const cases = [
    ['plain', '/old-page', '/old-page'],
    ['empty', '', ''],
    ['apostrophe', "/o'reilly", '/o&#39;reilly'],
    ['quotes', '/"quoted"', '/&quot;quoted&quot;'],
    ['backslash', '/path\\ending\\', '/path\\ending\\'],
    ['markup', '</b><div id="sseo-escaped-outside">marker</div>', '&lt;/b&gt;&lt;div id=&quot;sseo-escaped-outside&quot;&gt;marker&lt;/div&gt;'],
    ['entities', '&lt;tag&gt; &amp;', '&amp;lt;tag&amp;gt; &amp;amp;'],
    ['ampersand', '/page?a=1&b=2', '/page?a=1&amp;b=2'],
    ['replacement match', '/$&/$$/:uri', '/$&amp;/$$/:uri'],
    ['replacement suffix', "/$'/", '/$&#39;/'],
    ['replacement prefix', '/$' + String.fromCharCode(96) + '/', '/$' + String.fromCharCode(96) + '/'],
    ['unicode', 'Україна/Київ/їжак🦅', 'Україна/Київ/їжак🦅'],
    ['line breaks', 'line\nnext\tpart', 'line\nnext\tpart'],
    ['script-like text', '</script><script type="text/plain">marker</script>', '&lt;/script&gt;&lt;script type=&quot;text/plain&quot;&gt;marker&lt;/script&gt;'],
];

for (const [name, uri, escaped] of cases) {
    test('confirmation keeps URI as text: ' + name, () => {
        const sandbox = context();
        const template = '<p>Delete <b>:uri</b>?<br>Be careful.</p>';
        const message = sandbox.window.sSeo.redirectDeleteMessage(template, uri);
        assert.equal(message, '<p>Delete <b>' + escaped + '</b>?<br>Be careful.</p>');
        assert.equal(message.includes('<div id="sseo-escaped-outside">'), false);
    });

    test('static click handler passes unchanged data: ' + name, () => {
        const sandbox = context();
        const calls = [];
        sandbox.button = {dataset: {redirectId: '42', redirectUri: uri}};
        sandbox.deleteRedirect = (...args) => calls.push(args);
        const match = rowTemplate.match(/onclick="([^"]*)"/);
        assert.ok(match, 'The production delete button must have a click handler.');
        vm.runInContext(
            '(function () {' + match[1] + '}).call(button);',
            sandbox,
            {filename: 'redirect-delete-button', timeout: 1000}
        );
        assert.deepEqual(calls, [['42', uri]]);
    });
}

test('the production dialog uses the escaped message builder', () => {
    const match = redirectView.match(/message = window\.sSeo\.redirectDeleteMessage\(message, uri\);/);
    assert.ok(match, 'The dialog must use the tested escaping boundary.');
    const sandbox = context();
    sandbox.message = '<p>Delete <b>:uri</b>?</p>';
    sandbox.uri = '</b><div id="sseo-escaped-outside">marker</div>';
    vm.runInContext(match[0], sandbox, {filename: 'redirect-delete-message', timeout: 1000});
    assert.equal(
        sandbox.message,
        '<p>Delete <b>&lt;/b&gt;&lt;div id=&quot;sseo-escaped-outside&quot;&gt;marker&lt;/div&gt;</b>?</p>'
    );
});

test('a URI without a matching placeholder cannot change trusted markup', () => {
    const sandbox = context();
    assert.equal(
        sandbox.window.sSeo.redirectDeleteMessage('<p>Delete redirect?</p>', '<div>marker</div>'),
        '<p>Delete redirect?</p>'
    );
});
