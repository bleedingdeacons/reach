/**
 * Reach — the "I accept" button under the privacy policy, both on the page an
 * email links to and for somebody who has just signed in.
 */
(function () {
    'use strict';

    var cfg = window.REACH_PRIVACY || {};
    var button = document.getElementById('reach-privacy-accept');
    var statusEl = document.getElementById('reach-privacy-status');
    if (!button || !statusEl) return;

    var headers = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
    var details = { policy: cfg.policy };
    if (cfg.sessionToken) {
        headers['X-Reach-Token'] = cfg.sessionToken;
    } else {
        // Straight from the link, so the page never has to print it.
        details.token = new URLSearchParams(window.location.search).get('token') || '';
    }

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
            headers: headers,
            body: JSON.stringify(details)
        })
            .then(function (r) {
                // A server that fell over answers with a web page, not JSON.
                return r.json().catch(function () { return {}; }).then(function (body) {
                    if (!r.ok) throw new Error(body.message || 'That did not work. Please try again.');
                    return body;
                });
            })
            .then(function (body) {
                if (cfg.sessionToken) {
                    // The same address now gives them the page they came for.
                    window.location.reload();
                    return;
                }
                button.hidden = true;
                setStatus(
                    'Thank you. We have recorded that you accept'
                        + (body.emailed ? ' and emailed you a copy' : '')
                        + '. You can close this page.',
                    'success'
                );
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
