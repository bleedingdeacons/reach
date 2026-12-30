/**
 * Reach — "Add a responder" page.
 *
 * Checks the details before sending, for a quick answer. The server checks
 * them again, and its messages land against the same fields.
 */
(function () {
    'use strict';

    var cfg = window.REACH_CONFIG || {};
    var form = document.getElementById('reach-new-form');
    if (!form) return;

    var statusEl = document.getElementById('reach-new-status');
    var saveButton = document.getElementById('reach-new-save');
    var doneEl = document.getElementById('reach-new-done');
    var FIELDS = ['name', 'email', 'mobile', 'landline'];

    function field(name) {
        return document.getElementById('reach-new-' + name);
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
        saveButton.disabled = loading;
        saveButton.classList.toggle('is-loading', loading);
    }

    function showErrors(errors) {
        var first = null;
        FIELDS.forEach(function (name) {
            var message = errors[name] || '';
            document.getElementById('reach-new-' + name + '-error').textContent = message;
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
        if (!details.name) errors.name = 'Enter their anonymous name.';
        if (!details.email) {
            errors.email = 'Enter their email address.';
        } else if (!field('email').validity.valid) {
            errors.email = 'That does not look like an email address.';
        }
        if (!details.mobile) {
            errors.mobile = 'Enter their mobile number.';
        } else if (!isPhoneNumber(details.mobile)) {
            errors.mobile = 'That does not look like a phone number.';
        }
        if (details.landline && !isPhoneNumber(details.landline)) {
            errors.landline = 'That does not look like a phone number.';
        } else if (!details.landline && details.preferred_contact === 'Landline') {
            errors.landline = 'Enter a landline number, or choose to ring the mobile.';
        }
        return errors;
    }

    function showDone(body) {
        var sent = body.email === 'sent';
        var result = document.getElementById('reach-new-result');
        result.classList.toggle('reach-notice--success', sent);
        document.getElementById('reach-new-result-title').textContent = body.name + ' has been added';
        document.getElementById('reach-new-result-body').textContent = sent
            ? 'We have emailed them the privacy policy. They need to accept it before they can be certified.'
            : body.email === 'no_policy'
                ? 'We could not ask them to accept the privacy policy, because the site has no active one. '
                    + 'Once it does, they will be asked when they sign in, which they can do once they are In Training.'
                : 'The privacy policy email could not be sent. They will be asked to accept it when they sign in instead, '
                    + 'which they can do once they are In Training.';

        form.hidden = true;
        doneEl.hidden = false;
        result.focus();
    }

    document.getElementById('reach-new-another').addEventListener('click', function () {
        form.reset();
        showErrors({});
        doneEl.hidden = true;
        form.hidden = false;
        field('name').focus();
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();

        var details = {
            name: value('name'),
            email: value('email'),
            mobile: value('mobile'),
            landline: value('landline'),
            preferred_contact: form.querySelector('input[name="preferred_contact"]:checked').value
        };

        setStatus('');
        if (showErrors(check(details))) return;

        setLoading(true);
        fetch(cfg.respondersUrl, {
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
                return r.json().then(function (body) { return { status: r.status, ok: r.ok, body: body }; });
            })
            .then(function (response) {
                setLoading(false);
                if (response.status === 401) {
                    window.location = cfg.signInUrl;
                    return;
                }
                if (response.ok) {
                    showDone(response.body);
                    return;
                }
                var errors = response.body.data && response.body.data.fields;
                setStatus(response.body.message || 'That could not be saved. Please try again.', 'error');
                if (errors) showErrors(errors);
            })
            .catch(function () {
                setLoading(false);
                setStatus('Network error. Check the responders page before trying again, in case they were added.', 'error');
            });
    });
})();
