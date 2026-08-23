const lolight = require('lolight');
const {keys, dom} = require('../../util');
const safeHtml = require('../../util/safe-html');
const allsettings = require('../../core/settings');
const preview = require('./preview');

const win = global.window;
const XHR = win.XMLHttpRequest;
const settings = Object.assign({
    enabled: false,
    maxBytes: 5242880,
    styles: {}
}, allsettings['preview-txt']);
const maxBytes = Math.max(1, Math.min(52428800, Number(settings.maxBytes) || 5242880));
const preTpl = '<pre id="pv-content-txt"></pre>';
const divTpl = '<div id="pv-content-txt"></div>';

const updateGui = () => {
    const el = dom('#pv-content-txt')[0];
    if (!el) {
        return;
    }

    const container = dom('#pv-container')[0];
    el.style.height = container.offsetHeight + 'px';

    preview.setLabels([
        preview.item.label,
        preview.item.size + ' bytes'
    ]);
};

const requestTextContent = href => {
    return new Promise((resolve, reject) => {
        const xhr = new XHR();
        let settled = false;
        const callback = () => {
            if (!settled && xhr.readyState === XHR.DONE) {
                settled = true;
                try {
                    const content = xhr.responseText || '';
                    if (content.length > maxBytes) {
                        reject('file exceeds preview size limit');
                    } else {
                        resolve(content);
                    }
                } catch (err) {
                    reject(String(err));
                }
            }
        };

        xhr.open('GET', href, true);
        xhr.onreadystatechange = callback;
        xhr.onprogress = event => {
            if (!settled && event.loaded > maxBytes) {
                settled = true;
                xhr.abort();
                reject('file exceeds preview size limit');
            }
        };
        xhr.onerror = () => {
            if (!settled) {
                settled = true;
                reject('request failed');
            }
        };
        xhr.send();
    });
};

const load = item => {
    if (Number(item.size) > maxBytes) {
        return Promise.resolve(dom(divTpl).text('[preview unavailable: file exceeds size limit]'));
    }
    return requestTextContent(item.absHref)
        .catch(err => '[request failed] ' + err)
        .then(content => {
            const style = settings.styles[item.type];

            if (style === 1) {
                return dom(preTpl).text(content);
            } else if (style === 2) {
                return dom(divTpl).html(safeHtml.renderMarkdown(content));
            } else if (style === 3) {
                const $code = dom('<code></code>').text(content);
                win.setTimeout(() => {
                    lolight.el($code[0]);
                }, content.length < 20000 ? 0 : 500);
                return dom(preTpl).app($code);
            }

            return dom(divTpl).text(content);
        });
};

const init = () => {
    if (settings.enabled) {
        const typesToRegister = keys(settings.styles);
        // Fallback: ensure markdown types are always registered
        if (!typesToRegister.includes('txt-md')) {
            typesToRegister.push('txt-md');
        }
        if (!typesToRegister.includes('txt-readme')) {
            typesToRegister.push('txt-readme');
        }
        preview.register(typesToRegister, load, updateGui);
    }
};

init();
