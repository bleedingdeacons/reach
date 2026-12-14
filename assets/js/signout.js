/**
 * Reach — the sign-out button in a page's footer.
 *
 * Signing out revokes the session on the server, so it is a write and carries
 * the session token like any other.
 */
(function () {
    'use strict';

    var cfg = window.REACH_CONFIG || {};
    var button = document.getElementById('reach-signout');
    if (!button) return;

    button.addEventListener('click', function () {
        button.disabled = true;
        fetch(cfg.signOutUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Reach-Token': cfg.sessionToken || '' }
        })
            .then(function (r) {
                // fetch() resolves for 4xx too. Leaving on one of those would
                // tell them they were signed out while the session was live.
                if (!r.ok) { throw new Error('sign-out refused'); }
                window.location = cfg.signInUrl;
            })
            .catch(function () {
                button.disabled = false;
                window.alert('Could not sign you out. Please check your connection and try again.');
            });
    });
})();
