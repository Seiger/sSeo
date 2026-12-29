const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {loadConfig} = require('./config.cjs');

const registry = loadConfig();
const output = path.resolve(__dirname, '../build');
const pages = {'2.x': ['', 'user-guide', 'developer-guide', 'reference'],
    '1.x': ['', 'getting-started', 'admin', 'pro']};
let articles = 0, redirects = 0, images = 0;
const prefix = (locale) => locale === registry.defaultLocale ? '' : locale + '/';
const read = (route) => fs.readFileSync(path.join(output, route, 'index.html'), 'utf8');
const heading = (html) => html.match(/<h1\b[^>]*>(.*?)<\/h1>/s)?.[1];

// Verify rendered results as well as the source matrix, including legacy bookmarks.
for (const locale of Object.keys(registry.locales)) {
    for (const line of registry.lines) {
        const branch = line.route ? line.route + '/' : '';
        const source = registry.localeSources?.[locale] || locale;
        const translation = line.version === '1.x' && source !== 'uk' ? 'en' : source;
        for (const page of pages[line.version]) {
            const route = prefix(locale) + branch + page;
            const html = read(route);
            assert.ok(heading(html), route);
            assert.ok(html.includes('lang="' + source + '"'), route);
            assert.equal(heading(html), heading(read(prefix(translation) + branch + page)), route);
            assert.ok(html.includes('plugin-id-' + line.id), route);
            const other = registry.lines.find((entry) => entry.id !== line.id);
            const target = '/sSeo/' + prefix(locale) + (other.route ? other.route + '/' : '');
            assert.ok(html.includes('href="' + target + '"'), 'Missing version link on ' + route);
            articles++;
            if (page === 'admin' || page === 'user-guide') {
                const matches = [...html.matchAll(/src="\/sSeo\/([^"]+-screenshot-[^"]+)"/g)];
                assert.equal(matches.length, line.screenshots.length, route);
                for (const [, file] of matches) {
                    assert.ok(file.includes(line.id) && fs.existsSync(path.join(output, file)), file);
                    images++;
                }
            }
            if (line.version === '1.x' && page) {
                assert.ok(read(prefix(locale) + page).includes('url=/sSeo/' + route + '/"'), route);
                redirects++;
            }
        }
    }
}
console.log({articles, redirects, images});
