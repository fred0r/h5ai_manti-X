const {renderMarkdown, sanitize} = require('../../../src/_h5ai/public/js/lib/util/safe-html');
const {test} = require('scar');

test('safe html removes executable markup', () => {
    const html = sanitize('<img src="x" onerror="alert(1)"><script>alert(2)</script>');
    return html.includes('<img src="x">') && !html.includes('onerror') && !html.includes('script');
});

test('safe html removes dangerous URLs and form controls', () => {
    const html = sanitize('<a href="javascript:alert(1)">x</a><form><input name="x"></form>');
    return html.includes('<a>x</a>') && !html.includes('javascript:') && !html.includes('form');
});

test('safe markdown removes embedded html handlers', () => {
    const html = renderMarkdown('[safe](https://example.com)\n\n<img src=x onerror=alert(1)>');
    return html.includes('https://example.com') && !html.includes('onerror');
});
