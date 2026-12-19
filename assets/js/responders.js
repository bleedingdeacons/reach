/**
 * Reach — "Responders" page.
 *
 * Loads the list once and filters it here, so switching between "All" and
 * "Assigned to me" does not read (and audit) everybody's number again.
 *
 * The panellist-only buttons are drawn from what the server says the viewer is;
 * the server refuses anyone else whatever is drawn.
 */
(function () {
    'use strict';

    var cfg = window.REACH_CONFIG || {};
    var listEl = document.getElementById('reach-responders-list');
    var statusEl = document.getElementById('reach-responders-status');
    var filterEl = document.getElementById('reach-responders-filter');
    if (!listEl || !statusEl || !filterEl) return;

    var CERTIFIED = 'Certified';
    var responders = [];
    var isPanellist = false;
    var filter = 'all';

    function setStatus(el, message, kind) {
        el.textContent = message || '';
        el.classList.remove('is-error', 'is-success');
        if (kind) el.classList.add('is-' + kind);
    }

    /** Resolves with the body, or rejects with an Error fit to show. */
    function request(path, method, data, keepalive) {
        var headers = { 'Accept': 'application/json', 'X-Reach-Token': cfg.sessionToken || '' };
        if (data) headers['Content-Type'] = 'application/json';

        return fetch(cfg.respondersUrl + path, {
            method: method,
            credentials: 'same-origin',
            headers: headers,
            keepalive: !!keepalive,
            body: data ? JSON.stringify(data) : undefined
        }).catch(function () {
            throw new Error('Network error. Check your connection and try again.');
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (body) {
                if (r.status === 401) {
                    window.location = cfg.signInUrl;
                }
                if (!r.ok) {
                    throw new Error(body.message || 'That did not work. Please try again.');
                }
                return body;
            });
        });
    }

    function element(tag, className, text) {
        var el = document.createElement(tag);
        if (className) el.className = className;
        if (text) el.textContent = text;
        return el;
    }

    function actionButton(label, name, onClick) {
        var button = element('button', 'reach-result__request', label);
        button.type = 'button';
        button.setAttribute('aria-label', label + ' for ' + name);
        button.addEventListener('click', onClick);
        return button;
    }

    function nameElement(responder) {
        if (!responder.number) {
            return element('span', 'reach-responder__name', responder.name);
        }

        var link = element('a', 'reach-responder__name', responder.name);
        link.href = 'tel:' + responder.number.replace(/[^0-9+]/g, '');
        link.setAttribute('aria-label', 'Ring ' + responder.name);
        link.addEventListener('click', function () {
            // keepalive: the phone's dialler may take over the page before
            // this is sent. Ringing does not wait for it, or depend on it.
            request('/' + responder.id + '/call', 'POST', null, true).catch(function () {});
        });
        return link;
    }

    function row(responder) {
        var item = element('li', 'reach-result reach-responder');
        item.appendChild(nameElement(responder));

        var badges = element('div', 'reach-responder__badges');
        badges.appendChild(element(
            'span',
            'reach-result__badge' + (responder.certification === CERTIFIED ? ' reach-result__badge--good' : ''),
            responder.certification === 'None' ? 'Not certified' : responder.certification
        ));
        if (!responder.privacy_accepted) {
            badges.appendChild(element(
                'span',
                'reach-result__badge reach-result__badge--warn',
                'Awaiting privacy acceptance'
            ));
        }
        if (!responder.number) {
            badges.appendChild(element('span', 'reach-result__badge', 'No number'));
        }
        item.appendChild(badges);

        if (isPanellist) {
            var actions = element('div', 'reach-responder__actions');
            actions.appendChild(actionButton('Change certification', responder.name, function () {
                openDialog(responder);
            }));

            if (!responder.privacy_accepted) {
                var rowStatus = element('div', 'reach-dialog__status');
                rowStatus.setAttribute('role', 'status');
                var resend = actionButton('Resend privacy email', responder.name, function () {
                    resend.disabled = true;
                    setStatus(rowStatus, 'Sending…');
                    request('/' + responder.id + '/privacy-email', 'POST')
                        .then(function (body) {
                            if (body.email === 'sent') {
                                setStatus(rowStatus, 'Email sent.', 'success');
                            } else if (body.email === 'no_policy') {
                                setStatus(rowStatus, 'Not sent: there is no active privacy policy on the site.', 'error');
                            } else {
                                throw new Error('The email could not be sent. Please try again later.');
                            }
                        })
                        .catch(function (error) { setStatus(rowStatus, error.message, 'error'); })
                        .then(function () { resend.disabled = false; });
                });
                actions.appendChild(resend);
                item.appendChild(actions);
                item.appendChild(rowStatus);
            } else {
                item.appendChild(actions);
            }
        }

        return item;
    }

    function render() {
        var shown = responders.filter(function (responder) {
            return filter === 'all' || responder.mine;
        });

        listEl.textContent = '';
        shown.forEach(function (responder) { listEl.appendChild(row(responder)); });

        if (shown.length) {
            setStatus(statusEl, shown.length === 1 ? '1 responder' : shown.length + ' responders');
        } else {
            setStatus(statusEl, filter === 'mine' ? 'Nobody is assigned to you.' : 'There are no telephone responders yet.');
        }
    }

    filterEl.addEventListener('click', function (event) {
        var button = event.target.closest('button[data-filter]');
        if (!button || !responders.length) return;

        filter = button.getAttribute('data-filter');
        Array.prototype.forEach.call(filterEl.querySelectorAll('button'), function (other) {
            other.classList.toggle('is-active', other === button);
            other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
        });
        render();
    });

    function load() {
        return request('', 'GET')
            .then(function (body) {
                responders = body.responders || [];
                isPanellist = body.panellist === true;
                render();
            })
            .catch(function (error) { setStatus(statusEl, error.message, 'error'); });
    }

    // ── Changing a certification ────────────────────────────────────────

    var dialog = document.getElementById('reach-certify');
    var form = document.getElementById('reach-certify-form');
    var dialogStatus = document.getElementById('reach-certify-status');
    var warning = document.getElementById('reach-certify-warning');
    var saveButton = document.getElementById('reach-certify-save');
    var editing = null;

    function options() {
        return form.querySelectorAll('input[name="certification"]');
    }

    function chosen() {
        var checked = form.querySelector('input[name="certification"]:checked');
        return checked ? checked.value : '';
    }

    /** What ending this certification would cause; '' when nothing would. */
    function consequences(responder, level) {
        if (responder.certification !== CERTIFIED || level === CERTIFIED) return '';

        var parts = [];
        if (!responder.twelfth_stepper) {
            parts.push('They will no longer be able to sign in to Reach.');
        }
        if (responder.is_panellist) {
            parts.push('They will stop being a responder panellist.');
            if (responder.assigned_count === 1) {
                parts.push('1 responder is assigned to them.');
            } else if (responder.assigned_count > 1) {
                parts.push(responder.assigned_count + ' responders are assigned to them.');
            }
        }
        return parts.join(' ');
    }

    function updateWarning() {
        var text = consequences(editing, chosen());
        document.getElementById('reach-certify-warning-text').textContent = text;
        warning.hidden = text === '';
    }

    function openDialog(responder) {
        var blocked = !responder.privacy_accepted && responder.certification !== CERTIFIED;

        editing = responder;
        document.getElementById('reach-certify-name').textContent = responder.name;
        document.getElementById('reach-certify-blocked').hidden = !blocked;
        Array.prototype.forEach.call(options(), function (option) {
            option.checked = option.value === responder.certification;
            option.disabled = blocked && option.value === CERTIFIED;
        });
        setStatus(dialogStatus, '');
        updateWarning();
        dialog.showModal();
    }

    if (dialog && form) {
        form.addEventListener('change', updateWarning);
        document.getElementById('reach-certify-cancel').addEventListener('click', function () {
            dialog.close();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var level = chosen();
            if (!level || level === editing.certification) {
                dialog.close();
                return;
            }

            saveButton.disabled = true;
            saveButton.classList.add('is-loading');
            setStatus(dialogStatus, '');

            request('/' + editing.id + '/certification', 'POST', { certification: level })
                .then(function (body) {
                    editing.certification = body.certification;
                    if (body.certification !== CERTIFIED) editing.is_panellist = false;
                    dialog.close();
                    render();
                    setStatus(statusEl, editing.name + ' is now ' + (level === 'None' ? 'not certified' : level) + '.', 'success');
                })
                .catch(function (error) { setStatus(dialogStatus, error.message, 'error'); })
                .then(function () {
                    saveButton.disabled = false;
                    saveButton.classList.remove('is-loading');
                });
        });
    }

    load();
})();
