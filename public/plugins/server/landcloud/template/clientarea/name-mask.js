(function () {
    'use strict';

    var source = document.getElementById('landcloud-private-service-ids');
    if (!source) {
        return;
    }

    var ids;
    try {
        ids = JSON.parse(source.getAttribute('data-ids') || '[]');
    } catch (error) {
        return;
    }
    if (!Array.isArray(ids) || !ids.length) {
        return;
    }

    var privateIds = Object.create(null);
    ids.forEach(function (id) {
        privateIds[String(id)] = true;
    });

    function maskNames() {
        document.querySelectorAll('.cloud-name .name').forEach(function (element) {
            var value = String(element.textContent || '').trim();
            if (privateIds[value]) {
                element.hidden = true;
                element.setAttribute('aria-hidden', 'true');
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', maskNames, {once: true});
    } else {
        maskNames();
    }

    if (typeof MutationObserver === 'function') {
        var observer = new MutationObserver(maskNames);
        observer.observe(document.documentElement, {childList: true, subtree: true});
        window.setTimeout(function () {
            observer.disconnect();
            maskNames();
        }, 15000);
    }
}());
