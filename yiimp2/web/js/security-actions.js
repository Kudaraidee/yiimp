(function () {
    'use strict';

    function actionUrl(value) {
        var url = new URL(value, window.location.href);
        if (url.origin !== window.location.origin) return null;
        var base = (window.yiimpBaseUrl || '').replace(/\/$/, '');
        var path = url.pathname;
        if (base && path.indexOf(base + '/') !== 0) return null;
        path = path.slice(base.length).replace(/^\/+|\/+$/g, '');
        if (path === 'index.php' && url.searchParams.has('r')) path = url.searchParams.get('r');
        if (path.indexOf('admin/market/') === 0) path = path.slice(6);
        return (window.yiimpPostActions || []).indexOf(path) !== -1 ? url : null;
    }

    // Explicit POST for dialog buttons which previously navigated to a command URL.
    function post(value) {
        var url = actionUrl(value);
        var param = document.querySelector('meta[name="csrf-param"]');
        var token = document.querySelector('meta[name="csrf-token"]');
        if (!url || !param || !token) throw new Error('Protected action requires a same-origin URL and CSRF token.');
        var form = document.createElement('form');
        form.method = 'post';
        form.action = url.href;
        form.hidden = true;
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = param.content;
        input.value = token.content;
        form.appendChild(input);
        document.body.appendChild(form);
        HTMLFormElement.prototype.submit.call(form);
    }
    window.yiimpSecurity = {post: post};

    // Yii's delegated handler supplies the token and honors data-confirm/data-params.
    // Capture also covers command links added by periodically refreshed partials.
    document.addEventListener('click', function (event) {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest && event.target.closest('a[href]');
        if (link && actionUrl(link.href)) link.setAttribute('data-method', 'post');
    }, true);
}());
