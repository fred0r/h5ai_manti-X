const {each, dom} = require('./util');
const XHR = global.window.XMLHttpRequest;
const csrfMeta = global.window.document.querySelector('meta[name="h5ai-csrf-token"]');
const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

const addRequestToken = data => Object.assign({}, data, {_csrf: csrfToken});

const request = data => {
    return new Promise(resolve => {
        const xhr = new XHR();
        const on_ready_state_change = () => {
            if (xhr.readyState === XHR.DONE) {
                try {
                    resolve(JSON.parse(xhr.responseText));
                } catch (err) {
                    resolve({err, txt: xhr.responseText});
                }
            }
        };

        xhr.open('POST', '?', true);
        xhr.onreadystatechange = on_ready_state_change;
        xhr.setRequestHeader('Content-Type', 'application/json;charset=utf-8');
        xhr.send(JSON.stringify(addRequestToken(data)));
    });
};

const formRequest = data => {
    const $form = dom('<form method="post" action="?" style="display:none;"/>');

    each(addRequestToken(data), (val, key) => {
        dom('<input type="hidden"/>')
            .attr('name', key)
            .attr('value', val)
            .appTo($form);
    });

    $form.appTo('body');
    $form[0].submit();
    $form.rm();
};

module.exports = {
    request,
    formRequest
};
