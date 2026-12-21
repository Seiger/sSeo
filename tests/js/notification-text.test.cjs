const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const root = join(__dirname, '..', '..');
const managerScript = readFileSync(join(root, 'js/main.js'), 'utf8');
const redirectView = readFileSync(join(root, 'views/redirectsTab.blade.php'), 'utf8');
const indexView = readFileSync(join(root, 'views/index.blade.php'), 'utf8');

// Observe notifier arguments without loading alertify, a DOM, or network APIs.
function context() {
    const calls = [];
    const sandbox = vm.createContext({
        window: {addEventListener() {}},
        document: {addEventListener() {}},
        alertify: {
            success: (...args) => calls.push(['success', ...args]),
            error: (...args) => calls.push(['error', ...args]),
        },
        evo: {lang: {error_internet_connection: 'Connection failed'}},
    });
    vm.runInContext(managerScript, sandbox, {filename: 'js/main.js', timeout: 1000});
    return {sandbox, calls};
}

const cases = [
    ['ordinary text', 'Data saved!', 'Data saved!'],
    ['markup', '<b title="value">literal & text</b>', '&lt;b title=&quot;value&quot;&gt;literal &amp; text&lt;/b&gt;'],
    ['quotes', '"double" \'single\'', '&quot;double&quot; &#39;single&#39;'],
    ['backslash and newline', 'path\\ending\\\nnext', 'path\\ending\\\nnext'],
    ['entities', '&lt;tag&gt; &amp; &#39;', '&amp;lt;tag&amp;gt; &amp;amp; &amp;#39;'],
    ['script boundary', '</script><div id="sseo-escaped-outside">marker</div>', '&lt;/script&gt;&lt;div id=&quot;sseo-escaped-outside&quot;&gt;marker&lt;/div&gt;'],
    ['unicode', 'Помилка: Київ 🦅', 'Помилка: Київ 🦅'],
    ['replacement text', '$& $$ :uri', '$&amp; $$ :uri'],
    ['empty text', '', ''],
    ['null', null, ''],
    ['undefined', undefined, ''],
    ['zero', 0, '0'],
    ['false', false, 'false'],
];

for (const [name, message, escaped] of cases) {
    test('notification text is HTML escaped: ' + name, () => {
        const {sandbox} = context();
        assert.equal(sandbox.window.sSeo.escapeHtml(message), escaped);
    });

    test('both production AJAX error paths display text: ' + name, () => {
        const statements = [...redirectView.matchAll(/alertify\.error\(window\.sSeo\.escapeHtml\(response\?\.message \?\? evo\.lang\.error_internet_connection\)\);/g)];
        assert.equal(statements.length, 2, 'Create and delete errors must both escape the API message.');
        const {sandbox, calls} = context();
        sandbox.response = {message};
        for (const [statement] of statements) {
            vm.runInContext(statement, sandbox, {filename: 'redirect-error', timeout: 1000});
        }
        const expected = message == null ? 'Connection failed' : escaped;
        assert.deepEqual(calls, [['error', expected], ['error', expected]]);
    });

    test('both production flash notifiers display text and keep the delay: ' + name, () => {
        // PHP tests validate the real Js::encode output. Here the decoded value is
        // supplied directly so the actual notifier calls can be exercised in Node.
        const statements = [...indexView.matchAll(/alertify\.(success|error)\(window\.sSeo\.escapeHtml\(\{!!.*?!!\}\), 10\);/g)];
        assert.equal(statements.length, 2, 'Both flash kinds must use the text boundary.');
        const {sandbox, calls} = context();
        sandbox.message = message;
        for (const [statement] of statements) {
            const executable = statement.replace(/\{!!.*?!!\}/, 'message');
            vm.runInContext(executable, sandbox, {filename: 'flash-message', timeout: 1000});
        }
        assert.deepEqual(calls, [['success', escaped, 10], ['error', escaped, 10]]);
    });
}
