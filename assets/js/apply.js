/**
 * Reach — the "Apply" page, which is "Recommend" once signed in.
 *
 * Nothing is sent until every field passes. The server checks them again, and
 * its messages land against the same fields.
 */
(function () {
    'use strict';

    var cfg = window.REACH_APPLY || {};
    var form = document.getElementById('reach-apply-form');
    if (!form) return;

    var statusEl = document.getElementById('reach-apply-status');
    var submitButton = document.getElementById('reach-apply-submit');
    var FIELDS = ['name', 'mobile', 'email', 'group'];

    function field(name) {
        return document.getElementById('reach-apply-' + name);
    }

    function value(name) {
        return field(name).value.trim();
    }

    function setStatus(message, kind) {
        statusEl.textContent = message || '';
        statusEl.classList.remove('is-error');
        if (kind) statusEl.classList.add('is-' + kind);
    }

    function setLoading(loading) {
        submitButton.disabled = loading;
        submitButton.classList.toggle('is-loading', loading);
    }

    function showErrors(errors) {
        var first = null;
        FIELDS.forEach(function (name) {
            var message = errors[name] || '';
            document.getElementById('reach-apply-' + name + '-error').textContent = message;
            field(name).setAttribute('aria-invalid', message ? 'true' : 'false');
            if (message && !first) first = field(name);
        });
        if (first) first.focus();
        return first !== null;
    }

    function isPhoneNumber(text) {
        var digits = text.replace(/\D/g, '').length;
        return /^\+?[0-9 ().-]+$/.test(text) && digits >= 10 && digits <= 15;
    }

    function check(details) {
        var errors = {};
        if (!details.name) errors.name = 'Enter an anonymous name.';
        if (!details.mobile) {
            errors.mobile = 'Enter a mobile number.';
        } else if (!isPhoneNumber(details.mobile)) {
            errors.mobile = 'That does not look like a phone number.';
        }
        if (!details.email) {
            errors.email = 'Enter an email address.';
        } else if (!field('email').validity.valid) {
            errors.email = 'That does not look like an email address.';
        }
        if (!details.group) errors.group = 'Choose a home group.';
        return errors;
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();

        var details = {
            name: value('name'),
            mobile: value('mobile'),
            email: value('email'),
            group: Number(value('group'))
        };

        setStatus('');
        if (showErrors(check(details))) return;

        setLoading(true);
        fetch(cfg.applyUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Reach-Token': cfg.sessionToken || ''
            },
            body: JSON.stringify(details)
        })
            .then(function (r) {
                return r.json().then(function (body) { return { ok: r.ok, body: body }; });
            })
            .then(function (response) {
                setLoading(false);
                if (response.ok) {
                    form.hidden = true;
                    document.getElementById('reach-apply-done').hidden = false;
                    document.getElementById('reach-apply-result').focus();
                    return;
                }
                var errors = response.body.data && response.body.data.fields;
                setStatus(response.body.message || 'That could not be saved. Please try again.', 'error');
                if (errors) showErrors(errors);
            })
            .catch(function () {
                setLoading(false);
                setStatus('Something went wrong. Check your connection and try again.', 'error');
            });
    });
})();
