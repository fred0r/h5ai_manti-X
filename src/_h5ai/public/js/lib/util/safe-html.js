const createDOMPurify = require('dompurify');
const rawMarked = require('marked');

const win = global.window;
const DOMPurify = createDOMPurify.sanitize ? createDOMPurify : createDOMPurify(win);
const marked = (typeof rawMarked === 'function') ? rawMarked : rawMarked.parse;

const SANITIZE_OPTIONS = {
    USE_PROFILES: {html: true},
    ALLOW_DATA_ATTR: false,
    FORBID_TAGS: [
        'base', 'button', 'embed', 'form', 'iframe', 'input', 'link', 'meta',
        'object', 'script', 'select', 'style', 'template', 'textarea'
    ],
    FORBID_ATTR: ['style']
};

const sanitize = html => {
    const clean = DOMPurify.sanitize(String(html || ''), SANITIZE_OPTIONS);
    const template = win.document.createElement('template');
    template.innerHTML = clean;

    template.content.querySelectorAll('a[target="_blank"]').forEach(link => {
        link.setAttribute('rel', 'noopener noreferrer');
    });

    return template.innerHTML;
};

const renderMarkdown = markdown => sanitize(marked(String(markdown || '')));

module.exports = {
    renderMarkdown,
    sanitize
};
