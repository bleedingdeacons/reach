/**
 * Reach — the "I accept" button on the privacy policy page.
 */
(function () {
    'use strict';

    var cfg = window.REACH_PRIVACY || {};
    var button = document.getElementById('reach-privacy-accept');
    var statusEl = document.getElementById('reach-privacy-status');
    if (!button || !statusEl) return;

    // Straight from the link, so the page never has to print it.
    var token = new URLSearchParams(window.location.search).get('token') || '';

    function setStatus(message, kind) {
        statusEl.textContent = message;
        statusEl.classList.remove('is-error', 'is-success');
        if (kind) statusEl.classList.add('is-' + kind);
    }

    button.addEventListener('click', function () {
        button.disabled = true;
        button.classList.add('is-loading');
        setStatus('');

        fetch(cfg.acceptUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, policy: cfg.policy })
        })
            .then(function (r) {
                return r.json().then(function (body) {
                    if (!r.ok) throw new Error(body.message || 'That did not work. Please try again.');
                });
            })
            .then(function () {
                button.hidden = true;
                setStatus('Thank you. We have recorded that you accept. You can close this page.', 'success');
            })
            .catch(function (error) {
                button.disabled = false;
                button.classList.remove('is-loading');
                setStatus(
                    error instanceof TypeError
                        ? 'Network error. Check your connection and try again.'
                        : error.message,
                    'error'
                );
            });
    });
})();
