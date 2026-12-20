/*
 * Reach — shift sign-up client logic.
 *
 * Lists a day's shifts, or a week's, from Trusted's member-facing REST and lets
 * the signed-in responder sign up for the open ones and take themselves off
 * their own. For somebody signed in to train, cfg.trustedBase is Reach's
 * training rota instead, which answers in the same shape. Authentication piggy-backs on the Reach
 * session cookie (credentials: same-origin, no X-WP-Nonce — same rationale as
 * find.js); Trusted resolves the member from it via the trusted_signup_member
 * filter and enforces responder-only + one-member-per-shift server-side.
 */
(function () {
    'use strict';

    var cfg = window.REACH_CONFIG || {};
    var base = String(cfg.trustedBase || '').replace(/\/$/, '');

    var prevBtn = document.getElementById('reach-day-prev');
    var nextBtn = document.getElementById('reach-day-next');
    var statusEl = document.getElementById('reach-status');
    var form = document.getElementById('reach-shifts-form');
    var listEl = document.getElementById('reach-shifts-list');
    var submitBtn = document.getElementById('reach-shifts-submit');
    var signOutBtn = document.getElementById('reach-signout');
    var weekdayEl = document.getElementById('reach-day-weekday');
    var viewEl = document.getElementById('reach-shifts-view');

    if (!form || !listEl) { return; }

    // --- Helpers ------------------------------------------------------------

    function isoDate(d) {
        var y = d.getFullYear();
        var m = ('0' + (d.getMonth() + 1)).slice(-2);
        var day = ('0' + d.getDate()).slice(-2);
        return y + '-' + m + '-' + day;
    }

    function shiftDay(iso, delta) {
        var d = new Date(iso + 'T00:00:00');
        d.setDate(d.getDate() + delta);
        return isoDate(d);
    }

    // Remember the day the responder was last looking at so returning to the
    // page (or reloading) reopens on it instead of snapping back to today. The
    // value is a bare calendar date — no member data — so localStorage is fine
    // here. Wrapped in try/catch: private-mode / disabled storage just means we
    // fall back to today rather than throwing.
    var LAST_DAY_KEY = 'reach.shifts.lastDay';

    function rememberDay(iso) {
        try { window.localStorage.setItem(LAST_DAY_KEY, iso); } catch (e) { /* storage unavailable */ }
    }

    // Day or week, remembered the same way as the day.
    var VIEW_KEY = 'reach.shifts.view';
    var DAYS_IN_WEEK = 7;

    function rememberView(v) {
        try { window.localStorage.setItem(VIEW_KEY, v); } catch (e) { /* storage unavailable */ }
    }

    function recallView() {
        try {
            return window.localStorage.getItem(VIEW_KEY) === 'week' ? 'week' : 'day';
        } catch (e) {
            return 'day';
        }
    }

    function recallDay() {
        try {
            var v = window.localStorage.getItem(LAST_DAY_KEY);
            return (typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v)) ? v : null;
        } catch (e) {
            return null;
        }
    }

    // Show the chosen day as a full, unambiguous GB-formatted date, e.g.
    // "Tuesday 13 January 2026". Intl honours the explicit 'en-GB' locale on
    // every platform, unlike the native date field — Android Chrome takes that
    // field's displayed format from the device's system language and ignores
    // our lang="en-GB" attribute (which only takes effect on desktop Chrome).
    function longDate(iso) {
        return new Date(iso + 'T00:00:00').toLocaleDateString('en-GB', {
            weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'
        });
    }

    // "Monday 21 December": a day in a week, whose year is said once.
    function dayInWeek(iso) {
        return new Date(iso + 'T00:00:00').toLocaleDateString('en-GB', {
            weekday: 'long', day: 'numeric', month: 'long'
        });
    }

    // A week is shown as its first and last days, e.g.
    // "Sunday 20 December – Saturday 26 December 2026".
    function setWeekday(iso) {
        if (!weekdayEl) { return; }
        if (!iso) { weekdayEl.textContent = ''; return; }
        if (view !== 'week') { weekdayEl.textContent = longDate(iso); return; }
        var last = shiftDay(iso, DAYS_IN_WEEK - 1);
        weekdayEl.textContent = dayInWeek(iso) + ' – ' + dayInWeek(last) + ' ' + last.slice(0, 4);
    }

    function setStatus(message, kind) {
        statusEl.textContent = message || '';
        statusEl.classList.remove('is-error', 'is-success');
        if (kind) { statusEl.classList.add('is-' + kind); }
    }

    function toSignin() { window.location = cfg.signInUrl; }

    // Wrap fetch with the shared auth/credentials and JSON handling. Resolves to
    // { status, body }. A 401 (session gone) bounces straight to sign-in.
    //
    // X-Reach-Token goes on every call, not just the writes. These endpoints
    // belong to Trusted but authenticate with Reach's session cookie, so the
    // writes among them need the same anti-CSRF token as Reach's own — see
    // SessionCsrf. Attaching it here rather than at each call site is what
    // stops the next write added to this file from silently omitting it. The
    // read ignores it.
    function api(path, options) {
        options = options || {};
        options.credentials = 'same-origin';
        options.headers = Object.assign({
            'Accept': 'application/json',
            'X-Reach-Token': cfg.sessionToken || ''
        }, options.headers || {});
        if (options.body && typeof options.body !== 'string') {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(options.body);
        }
        return fetch(base + path, options).then(function (r) {
            if (r.status === 401) { toSignin(); return Promise.reject({ handled: true }); }
            return r.json().catch(function () { return {}; }).then(function (body) {
                return { status: r.status, body: body };
            });
        });
    }

    // --- Contacting whoever is on a shift -----------------------------------

    // The same two icons as the find page (Material Symbols, 24px viewbox).
    var ICON_PATHS = {
        call:    'M6.62 10.79c1.44 2.83 3.76 5.15 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.24.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z',
        message: 'M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z'
    };
    var SVG_NS = 'http://www.w3.org/2000/svg';

    function icon(name) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.classList.add('reach-icon');
        var path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', ICON_PATHS[name]);
        path.setAttribute('fill', 'currentColor');
        svg.appendChild(path);
        return svg;
    }

    // Numbers already fetched, by member ID; null for somebody without one.
    // Every fetch is audited as a look at that number, so each is asked for
    // once per visit rather than again on every change of day.
    var contacts = {};

    function reach(path, method, keepalive, data) {
        var headers = { 'Accept': 'application/json', 'X-Reach-Token': cfg.sessionToken || '' };
        if (data) { headers['Content-Type'] = 'application/json'; }
        return fetch(String(cfg.respondersUrl || '') + path, {
            method: method,
            credentials: 'same-origin',
            headers: headers,
            keepalive: keepalive,
            body: data ? JSON.stringify(data) : undefined
        });
    }

    function contactLink(scheme, iconName, via, id, label) {
        var a = document.createElement('a');
        a.className = 'reach-shift__contact';
        a.href = scheme + ':' + contacts[id].number.replace(/[^0-9+]/g, '');
        a.setAttribute('aria-label', label);
        a.appendChild(icon(iconName));
        a.addEventListener('click', function () {
            // keepalive: the dialler may take over the page before this is
            // sent. Ringing does not wait for it, or depend on it.
            reach('/' + id + '/call', 'POST', true, { via: via }).catch(function () {});
        });
        return a;
    }

    /** Turn the names of people with a number into links to it. */
    function linkNames() {
        Array.prototype.forEach.call(listEl.querySelectorAll('[data-member]'), function (el) {
            var id = el.getAttribute('data-member');
            var contact = contacts[id];
            if (!contact) { return; }

            var name = el.textContent;
            var group = document.createElement('span');
            group.className = 'reach-shift__contacts';

            var call = contactLink('tel', 'call', 'rota-call', id, 'Ring ' + name);
            call.appendChild(document.createTextNode(name));
            group.appendChild(call);

            if (contact.can_text) {
                group.appendChild(contactLink('sms', 'message', 'rota-text', id, 'Send a text message to ' + name));
            }

            el.parentNode.replaceChild(group, el);
        });
    }

    // The rota is shown without waiting for this, and stays as plain names if
    // it fails: the numbers are an extra, not what the page is for.
    function loadContacts(shifts) {
        linkNames();

        var missing = [];
        (shifts || []).forEach(function (s) {
            var id = String(s.assignee_id || '');
            if (id && !s.is_mine && s.assignee && !(id in contacts) && missing.indexOf(id) === -1) {
                missing.push(id);
            }
        });
        if (!missing.length) { return; }

        reach('/contacts/' + missing.join(','), 'GET', false).then(function (r) {
            return r.ok ? r.json() : Promise.reject();
        }).then(function (body) {
            missing.forEach(function (id) { contacts[id] = null; });
            (body.contacts || []).forEach(function (c) { contacts[String(c.id)] = c; });
            linkNames();
        }).catch(function () { /* names stay as they are */ });
    }

    // --- Rendering ----------------------------------------------------------

    // `days` is [{ date, shifts }]: one day, or a week of them. A week puts
    // each day's date over its shifts. `keepStatus` leaves the message
    // standing, so "Signed up for 2 shifts." outlives the refresh after it.
    function render(days, keepStatus) {
        listEl.innerHTML = '';
        var openCount = 0;
        var total = 0;
        var showDays = days.length > 1;

        days.forEach(function (day) {
            var shifts = day.shifts || [];
            total += shifts.length;

            if (showDays) {
                var heading = document.createElement('li');
                heading.className = 'reach-shift-day';
                heading.textContent = dayInWeek(day.date);
                listEl.appendChild(heading);
                if (!shifts.length) {
                    var none = document.createElement('li');
                    none.className = 'reach-shift-day__none';
                    none.textContent = 'No shifts.';
                    listEl.appendChild(none);
                }
            }

            shifts.forEach(function (s) { openCount += renderShift(s); });
        });

        submitBtn.hidden = openCount === 0;

        var period = showDays ? 'this week' : 'on this day';
        if (keepStatus) {
            return;
        }
        if (!total) {
            setStatus('No shifts ' + period + '.');
        } else if (openCount === 0) {
            setStatus('Every shift ' + period + ' is already covered.');
        } else {
            setStatus('');
        }
    }

    // Adds one shift's row; 1 when it is open, else 0.
    function renderShift(s) {
        var opened = 0;
        var li = document.createElement('li');
        li.className = 'reach-shift' + (s.is_open ? '' : ' is-taken');

        var time = document.createElement('span');
        time.className = 'reach-shift__time';
        time.textContent = s.start + '–' + s.end;

        var label = document.createElement('span');
        label.className = 'reach-shift__label';
        label.textContent = s.label || '';

        // Group time + label into a content column so they stack
        // (time over label) and the row grows downward at larger text
        // sizes instead of cramming onto a single line.
        var body = document.createElement('span');
        body.className = 'reach-shift__body';
        body.appendChild(time);
        body.appendChild(label);

        if (s.is_open) {
            opened = 1;
            var lbl = document.createElement('label');
            lbl.className = 'reach-shift__pick';
            var cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'reach-shift__check';
            cb.value = String(s.id);
            lbl.appendChild(cb);
            lbl.appendChild(body);
            li.appendChild(lbl);
        } else {
            var taken = document.createElement('span');
            taken.className = 'reach-shift__taken';
            taken.textContent = s.is_mine ? 'You' : (s.assignee || 'Taken');
            if (s.assignee_id && s.assignee && !s.is_mine) {
                taken.setAttribute('data-member', String(s.assignee_id));
            }

            // Badge + Remove live in a right-aligned actions cluster
            // that always follows the body, so the order is always
            // time/label → "You" → Remove, and the cluster stays
            // right-aligned (and wraps as a unit) at large text sizes.
            var actions = document.createElement('span');
            actions.className = 'reach-shift__actions';
            actions.appendChild(taken);

            li.appendChild(body);
            li.appendChild(actions);

            if (s.is_mine) {
                li.classList.add('is-mine');
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'reach-shift__remove';
                remove.textContent = 'Remove';
                remove.setAttribute('data-rota', String(s.id));
                actions.appendChild(remove);
            }
        }

        listEl.appendChild(li);

        return opened;
    }

    // --- Data ---------------------------------------------------------------

    // Monotonic load counter. Each loadDay() takes a ticket; when its response
    // arrives it only renders if it's still the latest request. This stops two
    // overlapping loads (rapid prev/next taps, or a refresh racing a nav on a
    // slow mobile connection) from resolving out of order and repainting twice.
    var loadSeq = 0;

    // `quiet` keeps the currently shown rows on screen while the refresh is in
    // flight instead of blanking to an empty "Loading…" state. The post-assign
    // / post-remove refreshes pass it so the list swaps in a single paint when
    // the new data lands — on a slow connection (Android Chrome) the old
    // teardown-then-wait-then-repaint was visible as a flicker. Day changes
    // (initial load, prev/next) stay loud: clearing is the right cue there.
    function loadDay(iso, quiet) {
        // Belt-and-braces: never fetch without a date. An empty iso would hit
        // /signup/shifts/ (no date segment) and surface as a load error; if we
        // somehow get here with nothing, fall back to the last shown day, or
        // today on first run.
        if (!iso) { iso = currentIso || today; }
        // currentIso is the source of truth for the shown day. The chosen day
        // is surfaced to the visitor through the weekday label between the
        // chevrons — there's no editable date field.
        currentIso = iso;
        rememberDay(iso);
        setWeekday(iso);

        var seq = ++loadSeq;

        if (!quiet) {
            setStatus('Loading…');
            listEl.innerHTML = '';
            submitBtn.hidden = true;
        }

        // A week is seven days' requests, made together.
        var dates = [iso];
        if (view === 'week') {
            for (var i = 1; i < DAYS_IN_WEEK; i++) { dates.push(shiftDay(iso, i)); }
        }

        Promise.all(dates.map(function (date) {
            return api('/signup/shifts/' + date, { method: 'GET' });
        })).then(function (resps) {
            // A newer load (or a day change) started after us — drop this stale
            // response rather than letting it overwrite fresher content.
            if (seq !== loadSeq) { return; }
            for (var j = 0; j < resps.length; j++) {
                var resp = resps[j];
                if (resp.status === 403) {
                    setStatus('You’re not registered as a telephone responder.', 'error');
                    return;
                }
                if (resp.status !== 200) {
                    setStatus((resp.body && resp.body.message) || 'Could not load shifts.', 'error');
                    return;
                }
            }
            var days = resps.map(function (resp, k) {
                return { date: dates[k], shifts: Array.isArray(resp.body) ? resp.body : [] };
            });
            render(days, quiet);
            loadContacts([].concat.apply([], days.map(function (d) { return d.shifts; })));
        }).catch(function (e) {
            if (e && e.handled) { return; }
            if (seq !== loadSeq) { return; }
            setStatus('Could not load shifts.', 'error');
        });
    }

    function submit() {
        var ids = Array.prototype.slice.call(listEl.querySelectorAll('.reach-shift__check:checked'))
            .map(function (cb) { return parseInt(cb.value, 10); });

        if (!ids.length) {
            setStatus('Pick at least one shift.', 'error');
            return;
        }

        submitBtn.disabled = true;
        submitBtn.classList.add('is-loading');

        api('/signup', { method: 'POST', body: { rota_ids: ids } }).then(function (resp) {
            submitBtn.disabled = false;
            submitBtn.classList.remove('is-loading');

            if (resp.status === 403) {
                setStatus('You’re not registered as a telephone responder.', 'error');
                return;
            }
            if (resp.status !== 201) {
                setStatus((resp.body && resp.body.message) || 'Sign-up failed.', 'error');
                return;
            }

            var assigned = (resp.body && resp.body.assigned) || [];
            var skipped = (resp.body && resp.body.skipped) || [];
            var msg = assigned.length === 1
                ? 'Signed up for 1 shift.'
                : 'Signed up for ' + assigned.length + ' shifts.';
            if (skipped.length) {
                msg += ' ' + skipped.length + ' were already taken.';
            }
            setStatus(msg, 'success');
            loadDay(currentIso, true); // quiet refresh so the now-taken shifts update without flicker
        }).catch(function (e) {
            submitBtn.disabled = false;
            submitBtn.classList.remove('is-loading');
            if (e && e.handled) { return; }
            setStatus('Sign-up failed.', 'error');
        });
    }

    function removeSignup(rotaId) {
        setStatus('Removing…');

        api('/signup/' + rotaId, { method: 'DELETE' }).then(function (resp) {
            if (resp.status === 403) {
                setStatus('You’re not registered as a telephone responder.', 'error');
                return;
            }
            if (resp.status !== 200) {
                setStatus((resp.body && resp.body.message) || 'Could not remove your sign-up.', 'error');
                return;
            }
            setStatus('Removed your sign-up.', 'success');
            loadDay(currentIso, true); // quiet refresh so the now-open shift updates without flicker
        }).catch(function (e) {
            if (e && e.handled) { return; }
            setStatus('Could not remove your sign-up.', 'error');
        });
    }

    // --- Wire up ------------------------------------------------------------

    // Anchor to the site timezone's "today" supplied by the server; fall back to
    // the device clock only if the config is missing or malformed.
    var today = (typeof cfg.today === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(cfg.today))
        ? cfg.today
        : isoDate(new Date());
    var currentIso = today;
    var view = recallView();

    // Reopen on the day last viewed, but never earlier than today: a remembered
    // past day (e.g. yesterday's "today" carried over the date boundary) has no
    // signable shifts, so fall back to today. ISO YYYY-MM-DD compares correctly
    // as a string.
    var remembered = recallDay();
    var startIso = (remembered !== null && remembered >= today) ? remembered : today;

    function step() { return view === 'week' ? DAYS_IN_WEEK : 1; }

    function setNavLabels() {
        var unit = view === 'week' ? 'week' : 'day';
        prevBtn.setAttribute('aria-label', 'Previous ' + unit);
        nextBtn.setAttribute('aria-label', 'Next ' + unit);
    }

    function setView(v) {
        view = v === 'week' ? 'week' : 'day';
        rememberView(view);
        setNavLabels();
        if (viewEl) {
            Array.prototype.forEach.call(viewEl.querySelectorAll('[data-view]'), function (b) {
                var on = b.getAttribute('data-view') === view;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }
    }

    prevBtn.addEventListener('click', function () {
        loadDay(shiftDay(currentIso, -step()));
    });
    nextBtn.addEventListener('click', function () {
        loadDay(shiftDay(currentIso, step()));
    });
    if (viewEl) {
        viewEl.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-view]') : null;
            if (!b || b.getAttribute('data-view') === view) { return; }
            setView(b.getAttribute('data-view'));
            loadDay(currentIso);
        });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });

    listEl.addEventListener('click', function (e) {
        var btn = e.target;
        if (!btn.classList || !btn.classList.contains('reach-shift__remove')) { return; }
        var rotaId = parseInt(btn.getAttribute('data-rota'), 10);
        if (rotaId > 0 && window.confirm('Remove your sign-up for this shift?')) {
            removeSignup(rotaId);
        }
    });

    if (signOutBtn) {
        signOutBtn.addEventListener('click', function () {
            fetch(cfg.signOutUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Reach-Token': cfg.sessionToken || '' }
            })
                .then(function (r) {
                    // fetch() resolves for 4xx too; see find.js. Only
                    // leave the page once the session is really revoked.
                    if (!r.ok) { throw new Error('sign-out refused'); }
                    window.location = cfg.signInUrl;
                })
                .catch(function () {
                    setStatus('Could not sign you out. Please try again.');
                });
        });
    }

    setView(view);
    loadDay(startIso);
})();
