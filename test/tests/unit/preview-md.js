const {renderMarkdown} = require('../../../src/_h5ai/public/js/lib/util/safe-html');
const {test} = require('scar');

test('marked renders markdown', () => {
    const md = '# Heading\n\n**Bold** text';
    const html = renderMarkdown(md);
    return html.indexOf('<h1') >= 0 && html.indexOf('<strong') >= 0;
});
