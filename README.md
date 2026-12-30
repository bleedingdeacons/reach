# Reach

[![CI](https://github.com/bleedingdeacons/reach/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bleedingdeacons/reach/actions/workflows/ci.yml)
[![Semgrep](https://github.com/bleedingdeacons/reach/actions/workflows/semgrep.yml/badge.svg?branch=main)](https://github.com/bleedingdeacons/reach/actions/workflows/semgrep.yml)
[![Coverage Status](https://coveralls.io/repos/github/bleedingdeacons/reach/badge.svg?branch=main)](https://coveralls.io/github/bleedingdeacons/reach?branch=main)
![PHPStan](https://img.shields.io/badge/dynamic/yaml?url=https%3A%2F%2Fraw.githubusercontent.com%2Fbleedingdeacons%2Freach%2Fmain%2Fphpstan.neon.dist&query=%24.parameters.level&label=PHPStan&prefix=level%20&color=brightgreen)
![PHPCS](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2Fbleedingdeacons%2Freach%2Fmain%2F.phpcs.xml.dist&query=%2Fruleset%2Frule%5B1%5D%2F%40ref&label=PHPCS&color=brightgreen)
![Version](https://img.shields.io/badge/version-1.112.0-blue)
![PHP](https://img.shields.io/badge/php-8.5%2B-777bb4)
![Licence](https://img.shields.io/badge/licence-MIT%20(Modified)-green)

Public-facing front end for finding 12th-step members. Email-verified sign-in via Google, Microsoft, Apple, or Facebook, and a mobile-first finder UI.

## Requirements

- WordPress 6.1+
- PHP 8.5+ with `openssl` and `json`
- [Unity](https://github.com/bleedingdeacons/unity) and [Scrutiny](https://github.com/bleedingdeacons/scrutiny) must be active

OAuth sign-in — the four providers, ID-token verification and sign-in state — comes from the [Guardian](https://github.com/bleedingdeacons/guardian) library, which Reach requires through Composer and ships in its own `vendor/`. Fellowship bundles it too; whichever plugin loads it first supplies it to both, so the two move to a new Guardian major together.

Reach hooks into Unity on `unity/loaded` and uses Unity's `MemberRepository` to source members. Every member surfaced is audit-logged through Scrutiny with the requesting visitor's verified email attached, so a regulator can answer "which Reach user saw this member's numbers, and when" from Scrutiny's audit table.

## Pages

| URL              | Purpose                                                                   |
| ---------------- | ------------------------------------------------------------------------- |
| `/reach/signin`  | OAuth buttons — Google, Microsoft, Facebook, Apple. No password, no account.  |
| `/reach/apply`   | Apply to be a telephone responder. Public: reached from the Apply button on the sign-in page. Once signed in it is the Recommend button on the menu. |
| `/reach/find`    | Postcode/area input + gender filter + nearest members list + sign-out.    |
| `/reach/responders` | Every telephone responder, as links to ring them. It can be narrowed by name. Panellists can add one and change a certification. |
| `/reach/responders/new` | Add a responder. Panellists only. |
| `/reach/shifts`  | The rota, a day or a week at a time: sign up for open shifts and take yourself off your own. |
| `/reach/privacy?token=…` | Read and accept the privacy policy. Public: reached from an emailed link. |

All of them render outside the WordPress theme — they're standalone mobile views.

## Sign-in flow

**Google / Microsoft / Facebook** — server-side OAuth 2.0 authorization-code flow:

```
/reach/signin
  → click "Continue with Google"
  → GET /reach/v1/oauth/start?provider=google
    (Reach mints CSRF state + nonce + PKCE verifier, stores them as a
     transient, 302 to the provider)
  → provider sign-in
  → GET /reach/v1/oauth/callback?code=...&state=...
    (Reach consumes the state, exchanges the code, verifies the ID token,
     sets the signed session cookie, 302 to /reach/find)
```

Facebook requires PKCE on the web flow; that is handled inside
Guardian's `FacebookProvider`, which also POSTs to the token endpoint
so the client secret stays out of URLs. Google and Microsoft don't
need PKCE but receive a verifier anyway and ignore it — the controller
mints one for every server-side flow.

**Facebook relay addresses** — if a user declines to share their email
in Facebook's consent dialog, Facebook hands Reach back an anonymised
address on `*.facebook.com` (e.g. `hash@privaterelay.facebook.com`).
Reach can't use those as a contact address — Facebook doesn't forward
mail behind them — and a contactable email is required to verify a
user, so the OAuth callback refuses sign-in rather than issuing a
session. The user needs to sign in again and share their email, or use
a different provider. Apple's `privaterelay.appleid.com` is *not*
treated as anonymised: Apple genuinely forwards mail through its relay.
It still matches no member's record, though, so a first Apple sign-in
with Hide My Email is refused (`apple_hidden_email`) — see the Apple
flow below.

**Sign-in refusals are friendly pages, not JSON.** When the server-side
callback can prove who someone is but can't let them in — an
unregistered member (`not_eligible`), a suspended one (`suspended`), an unusable relay address
(`email_required`), or a failed/expired attempt (`signin_failed`) — it
redirects the browser back to `/reach/signin?reach_error=<code>`
instead of returning a raw `WP_Error`. The sign-in template maps each
code to a styled notice (the M3 error-container banner) so the user
gets a readable message and the sign-in buttons to try again. The
client-side Apple flow does the same: on a refused verification its JS
reloads the sign-in page with the matching `reach_error` code. Unknown
codes fall back to a generic message, so a bare JSON error is never
shown.

**Apple** — client-side flow via Apple's JS SDK. The button (and the
SDK) is only sent to Apple devices — iPhone, iPad, Mac — judged from the
user-agent by `Auth\AppleDevice`; everyone else gets the other providers
and the password form. The Apple endpoints themselves stay open to any
device.

```
/reach/signin
  → click "Continue with Apple"
  → GET /reach/v1/oauth/apple/start (returns {state, nonce})
  → AppleID.auth.signIn() opens Apple's popup
  → POST /reach/v1/oauth/apple {id_token, state}
    (Reach verifies the ID token against Apple's JWKS, sets the cookie,
     returns {redirect: "/reach/find"})
```

**Apple is matched by user id, not email.** Apple sends the email
reliably only on the first authorisation; a returning user's token may
have none. Guardian's `AppleProvider::verifySignIn()` (1.3.0+) returns
Apple's stable `sub` with or without an email, and
`Auth\AppleAccountLink` resolves it:

1. A member carrying `sub` as the Unity extended value `AppleUserId` is
   the member, whatever email Apple sent.
2. Otherwise, no email → refused, `apple_no_email`.
3. Otherwise a member with that email is the member, and once the
   eligibility gate passes Reach stores `AppleUserId` on them (audited
   through Scrutiny).
4. Otherwise refused: `apple_hidden_email` for a Hide My Email relay,
   `not_eligible` for anything else.

The session carries the member's own Unity address, not Apple's, so
`CurrentSession` resolves it the usual way. The value is listed on the
member's edit screen in wp-admin (Amber's **Extended values** box). If
an older Guardian was autoloaded first by another plugin, the provider
has no `verifySignIn()` and Reach falls back to matching by email only.

## Session model

After a successful sign-in Reach issues an HMAC-signed cookie (`reach_session`):

- `HttpOnly`, `Secure` (when over HTTPS), `SameSite=Lax`
- Payload contains the verified email, provider name, provider's `sub`, issued-at, and expiry — nothing else
- Signed with HMAC-SHA256 keyed by `wp_salt('logged_in')` so salt rotation invalidates all sessions
- 12-hour TTL

No WordPress users are created. There is no server-side session table. The cookie *is* the session.

## REST API

| Endpoint                                   | Method | Purpose                            |
| ------------------------------------------ | ------ | ---------------------------------- |
| `/reach/v1/oauth/start?provider=...`       | GET    | Start Google/Microsoft/Facebook flow |
| `/reach/v1/oauth/callback`                 | GET    | OAuth callback target              |
| `/reach/v1/oauth/apple/start`              | GET    | Issue state+nonce for Apple SDK    |
| `/reach/v1/oauth/apple`                    | POST   | Verify Apple ID token              |
| `/reach/v1/oauth/signout`                  | POST   | Clear the session cookie           |
| `/reach/v1/session`                        | GET    | Returns current session info       |
| `/reach/v1/nearest-members`                | GET    | Nearest 12th-step members by area  |
| `/reach/v1/call-attempts`                  | POST   | Record an attempt to call a member |
| `/reach/v1/responders`                     | GET    | Every telephone responder          |
| `/reach/v1/responders`                     | POST   | Add a responder (panellists)          |
| `/reach/v1/responders/{id}/call`           | POST   | Record that a number was tapped    |
| `/reach/v1/responders/{id}/certification`  | POST   | Change a certification (panellists)   |
| `/reach/v1/privacy-acceptance`             | POST   | Accept the privacy policy, by emailed token |
| `/reach/v1/privacy-acceptance/signed-in`   | POST   | Accept the privacy policy, signed in |
| `/reach/v1/applications`                   | POST   | Apply to be a telephone responder, or recommend one (public) |
| `/reach/v1/training/signup/shifts/{date}`  | GET    | A day of the training rota (trainees only) |
| `/reach/v1/training/signup`                | POST   | Book training shifts (trainees only) |
| `/reach/v1/training/signup/{rota}`         | DELETE | Unbook a training shift (trainees only) |

## Responders

A **responder** is any member ticked Telephone Responder, whatever their certification. A **panellist** is any member with Responder Panellist set to Yes (`Member::isTelephonePanellist()`), who need not be a responder, or certified. Being one is enough to sign in, and Reach asks on every request.

A responder whose certification is **In Training** can sign in to practise; see [Training](#training) below.

A member whose certification is **Suspended** cannot sign in, whatever else they are, and taking Telephone Responder off them does not change that. Anyone already signed in is stopped at their next request. The sign-in page tells them why, but only once they have proved the email is theirs: a wrong password and a password-reset request answer as they do for anybody.

- A responder a panellist adds starts with certification None, assigned to that panellist. The email address and anonymous name must not already be in use, and intergroup addresses are refused, as in WordPress (Reach applies Amber's `amber_intergroup_email_domains` filter).
- A panellist can set a responder to In Training, Pending, Certified or Suspended. None and Applied are where people start and cannot be chosen, and somebody Certified cannot go back to In Training. WordPress still offers every stage to anyone allowed to edit them there.
- Nobody can be moved to Certified until they have accepted the privacy policy. Anyone already certified is unaffected.
- The active privacy policy is emailed, once, to a responder a panellist adds, with a personal link. Opening the link changes nothing, because mail scanners open links; pressing **I accept** records the date, version, exact wording and the method `reach-web`. Links last 30 days and work once. Only a SHA-256 of the token is stored, as the member's Unity extended values `ReachPrivacyToken` and `ReachPrivacyExpires`.
- With no active policy no email is sent, and the panellist is told.
- Anyone who signs in without having accepted the active version, In Training included, is shown it in place of the page they asked for, and gets that page once they press **I accept**. With no active policy they are not asked.
- Somebody who accepted another version is asked again, at sign-in or at their next page if they are already signed in. Versions are free text, so any difference counts, not just a higher number. Editing the wording without changing the version asks nobody. An older acceptance is still enough to be certified.
- Whichever way they accept, they are emailed a copy: when, how, the version and the wording. If it cannot be sent the acceptance still stands.

### Applying and recommending

**Apply**, on the sign-in page, asks for an anonymous name, mobile number, email address and home group. All four are required, and checked in the browser and again by the server. **Recommend**, at the bottom of the menu, is the same form for putting somebody else forward. What happens depends on who the details belong to, looked for in this order:

| The details belong to | Result |
| --------------------- | ------ |
| a member with that name, mobile number and home group | Treated as that member, as below |
| a member with that name, but not both of the others | Refused: the name is already in use |
| a member with that email address | Treated as that member, as below |
| nobody | A new member, ticked Telephone Responder, with certification Applied, no panellist and not verified |

A member found that way is changed only if their certification is None:

| Certification | Result |
| ------------- | ------ |
| None | Ticked Telephone Responder and moved to Applied; nothing else changes |
| any other stage | Nothing changes |

The form is public and proves nothing, so it never changes a member's details, email address included: that would let the sender sign in as them. It gives away nothing about who is a member except that a name is in use. A new member is not **verified** (`Member::isVerified()`), and cannot use Link or Monitor until somebody ticks **Verified** on their record in WordPress. Reach itself does not look at it. No privacy email is sent: they are asked to accept when they sign in, which they can do once they are In Training. Submissions are limited to 20 an hour per person signed in, or per IP address.

Needs Unity, TSML for Unity and Scrutiny at the versions that settle panellist status and name who made a change.

## Training

A telephone responder whose certification is **In Training**, and who is not let in some other way (as a 12th stepper or a panellist), can sign in to practise. Every page they are shown says it is training, in a notice at the top and with "Training" under the sign-out button, and everything on it is made up and built into Reach (`Reach\Training`), so nothing they do can touch, or be confused with, what is stored on the server:

- **Search** runs over a directory of 35 made-up 12th steppers around Bristol. Measured from central Bristol (BS1), each of the find page's distance steps (1, 2, 5 and 10 km) has one for every combination of genders they accept, and between them they show every availability, both transport answers, each way of being rung and each responsiveness badge. Two cover two areas each, one accepts nobody, one has only a landline and three are further than 10 km. The outcome buttons work and record nothing.
- **Responders** lists 20 made-up responders, with unique names (a first name and an initial) and numbers. Most are certified, with one at each other stage.
- **Shift sign-up** is a made-up rota running four weeks ahead, with other responders on about half the shifts. A trainee can book and unbook open shifts and ring or text whoever is on the others. Their bookings are kept in a transient of their own (`reach_training_shifts_<member id>`), not in Trusted, and nobody else sees them.
- Lookup, Request 12th Step and Recommend are left off their menu, and their pages show the menu instead.

The numbers are from the ranges Ofcom keeps for drama (07700 900xxx and 0117 496 0xxx), so they ring nobody, and the ids start at 990000001, far above any post id. Nothing in training is audited: nobody's personal data is shown.

How it is kept apart: `CurrentSession::get()` and `member()` still refuse a trainee, so every endpoint that serves real data goes on refusing them without knowing training exists. A trainee has `CurrentSession::training()` instead, which only the search, call-attempt, responders and training-rota endpoints accept, and those serve them from `TrainingMode`. The one exception is `privacy-acceptance/signed-in`, which records a trainee's acceptance of the privacy policy on their own record. Trusted's sign-up routes are not among them, so a trainee cannot reach the real rota. The rule for who trains is `OutreachEligibility::trains()`, asked again on every request, so moving somebody to Certified gives them the real thing at their next click.

## Call attempts and responsiveness signal

Each result on the find page can show a short badge — *Reached recently*, *No recent reply*, or *Number may be out of date* — and three outcome buttons under the contact links: **Spoke**, **No answer**, **Wrong / bad number**. The badge is a coarse hint to the next caller; the buttons let the current caller record what happened.

Outcomes are stored in `wp_reach_call_attempts` (one row per attempt). Rules:

- Only the Reach user who was shown a member can log an outcome for that member. Each result carries a short-lived HMAC token binding (viewer email, member id); the POST verifies it.
- Repeat taps by the same viewer against the same member within 30 minutes update the existing row instead of creating duplicates.
- Every recorded attempt creates one Scrutiny audit entry with the outcome and viewer in the source detail. The free-text `note` field is for the caller's own context and is **never** written to the audit trail.

Badges are computed at request time over the last 14 days from `wp_reach_call_attempts`. Thresholds (in `ResponsivenessScorer`):

- *Reached recently* — at least one `reached` outcome in the window. Beats everything else.
- *Number may be out of date* — `wrong_or_bad_number` reports from 2+ distinct viewers.
- *No recent reply* — `no_answer` outcomes totalling 3+, from 2+ distinct viewers, with no successful `reached` in the window.

The distinct-viewer requirement is deliberate: it prevents a single frustrated caller from labelling a member unresponsive.

### Privacy note

Members do not directly see these badges, but the signal *is* a new kind of data exposure: other Reach users can see that a member hasn't been answering recently. Admins should mention this in their member onboarding so it isn't a surprise. The badges are intentionally coarse — no counts, no dates, no caller identities are surfaced to other users.

### Admin view

The Reach plugin adds a top-level **Reach** menu in WP admin with two pages:

- **Call attempts** (default) — read-only list of every recorded attempt with filters for member ID, viewer email substring, outcome, and date range. Each row shows the member's anonymous name and area resolved live via Unity's `MemberRepository`, with the bare member ID alongside (and an explicit "member not found" note for deleted members). Clicking through to the detail view also shows the caller's free-text note — the one place that note is ever displayed.
- **Authentication** — the OAuth provider configuration page (previously under *Settings → Reach*). Same `manage_options` gate as before.

The Call attempts page is gated by `scrutiny_view_personal_data`, matching the rest of the personal-data surfaces in the stack. A WP admin without that capability sees the menu but not the Authentication submenu (which still needs `manage_options`).

Member lookup is batched: each page of results triggers exactly one `MemberRepository::findAll(['post__in' => ...])` call so the per-row hydration that follows lands on WP's object cache.

The Call attempts page is deliberately read-only. Edits and deletions would undermine Scrutiny's audit log (which records the attempt as having happened) and create a tempting "tidy up" path that quietly suppresses uncomfortable patterns. If a correction is needed, the caller can log a new attempt with the corrected outcome — the scorer's "reached recently wins" rule will surface the latest reality.

## Hand, now Monitor

Reach used to be the server side of Hand, the telephone-responder
handset app: device enrolment, alerts and their push delivery, the
`reach_send_alert()` API, the `reach/v1/auth/device/*`, `reach/v1/alerts`,
`reach/v1/members` and `reach/v1/committees` routes, and the **Hand
devices** and **Send message** admin screens. In October 2026 the app
became **Monitor** and its server side moved to the Monitor module of
[Sentinel](https://github.com/bleedingdeacons/sentinel)
(`sentinel_monitor_send_alert()`, `wp-json/sentinel/v1/`). Reach 1.100.1
removed its copy.

Sentinel started from empty tables of its own, so on upgrade Reach drops
the five Hand tables (`reach_devices`, `reach_alerts`,
`reach_alert_acks`, `reach_alert_contacts`, `reach_alert_replies`),
clears the Firebase service account and the iOS critical-alerts switch
from its settings, and takes back the `reach_send_alerts` and
`reach_manage_devices` capabilities. That is schema version 10; see
`Reach\Core\Schema::removeHand()`.

## Admin guide

**Reach → Help** opens the bundled admin guide
(`assets/docs/reach.html`) in its own tab: responder set-up,
certification, and what to check when a responder cannot sign in.
Same pattern as Trusted's and Amber's Help submenus — the click is
intercepted so the guide's back button refocuses the admin tab rather
than reloading it.

## Audit logging

Every result returned by `/reach/v1/nearest-members` produces one `logBatch` entry in Scrutiny per member per audited PII field — `mobile_number` always, plus `landline_number` for the members who have one — with a structured `detail` string identifying the viewer:

```
caller:Alice K.#42
```

…or `caller:unknown` when the verified email matches no Unity member record. Call attempts logged via `/reach/v1/call-attempts` use the same prefix plus the outcome label:

```
caller:Alice K.#42;result:Spoke
```

The responder pages use the same shape: a `view` for each number listed, a `call` when a number is tapped, `create`, `update` and `message` for a responder added, a certification changed (`…;result:Pending to Certified`) and a policy emailed, and an `update` by the responder when they accept, with a `message` for the copy they are sent. A recommendation is a `create` or an `update` by whoever sent it (`…;result:Recommended`), and an application is one by `caller:unknown`, as nothing has proved who sent it. Scrutiny's own tracker logs the new member and each changed field as well, so those appear twice: once with who did it, once with what the field became.

Scrutiny's audit admin parses this shape and renders the name as a link to the viewer/caller's member edit page. The raw email is never written to the audit row.

So "which Reach visitor saw which member's numbers, and when, and which attempts they then logged" is answerable directly from Scrutiny's audit table.

## OAuth credentials

Settings → Reach. Client IDs are stored as plain options; client secrets are AES-256-GCM encrypted at rest, keyed by `wp_salt('auth')`. Empty submission of a secret field leaves the existing value untouched; an explicit checkbox is needed to remove a stored secret.

Redirect URIs to register with each provider:

- Google / Microsoft / Facebook: `https://your-site.example/wp-json/reach/v1/oauth/callback`
- Apple: `https://your-site.example/reach/signin` (used as the popup origin)

## Testing

Install the dev dependencies and run the suite from the plugin directory:

```bash
composer install
```

| Command | Description |
|---|---|
| `composer test` | Run the test suite (Pest) |
| `composer phpstan` | Run PHPStan static analysis |

The tests are written in [Pest](https://pestphp.com), running on PHPUnit, and
live in `tests/`. Run them with Pest, not PHPUnit directly —
`vendor/bin/phpunit` cannot load Pest's closure-based files. `tests/Pest.php`
binds every spec to `Reach\Tests\ReachTestCase` (except `UserAgentTest`, on
wp-mocks' own `TestCase`), which is what gives them Brain Monkey and the
WordPress stand-ins.

Line coverage is reported to [Coveralls](https://coveralls.io/github/bleedingdeacons/reach?branch=main)
on every CI run — see the coverage badge at the top of this file.

---

## License

MIT (Modified). See `LICENSE`.
