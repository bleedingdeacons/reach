<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\CallAttempts\AttemptTokenMinter;
use Reach\CallAttempts\CallAttemptRepository;
use Reach\CallAttempts\ResponsivenessScorer;
use Reach\Core\RateLimiter;
use Reach\Resolution\NearestMembersResolver;
use Reach\Resolution\ResolutionResult;
use Reach\Resolution\ScoredMember;
use Reach\Session\CurrentSession;
use Reach\Session\Session;
use Reach\Session\SessionCsrf;
use Reach\Training\TrainingMode;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Unity\Members\Availability;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_ensure_response;

/**
 * REST controller: nearest 12th-step members for Reach visitors.
 *
 * Authentication & audit
 * ----------------------
 * Reach visitors are proof-of-email holders via the Reach session cookie,
 * not WordPress users. The permission callback requires a session that
 * {@see CurrentSession} has both verified and *authorised* — the member
 * behind it is re-checked against {@see \Reach\Auth\OutreachEligibility}
 * on every request, so a withdrawn role closes this endpoint at the
 * viewer's next search rather than whenever their cookie happens to
 * expire.
 *
 * Every result returned is audit-logged through Scrutiny in a structured
 * `caller:<name>#<member id>` detail format (or `caller:unknown` when
 * the member carries no anonymous name), which the Scrutiny admin
 * renders as a linked "Caller: <name>" entry matching the format used by
 * the call-attempt audit. The raw email is never written to the audit
 * row — Scrutiny's contract forbids raw PII in `detail`, and on installs
 * where every Reach lookup runs under one shared WP account the
 * anonymous name is the only useful "who triggered this" signal a
 * regulator can reconstruct from the audit table.
 *
 * The 12th-stepper flag is deliberately *not* a further gate here,
 * matching CallAttemptController: a certified telephone responder who
 * legitimately reaches this endpoint still appears under their anonymous
 * name.
 *
 * Auditing records what was seen; it does not bound it. The per-viewer
 * search cap below is what stops a single session copying the directory
 * — see {@see SEARCH_MAX}.
 *
 * Training
 * --------
 * Somebody signed in to train ({@see CurrentSession::training()}) searches
 * the made-up {@see \Reach\Training\TrainingDirectory} instead, through the
 * same resolver and the same response. Nothing is audited, as nobody's
 * personal data is shown, and the badges come from the directory rather
 * than from recorded call attempts.
 */
final class NearestMembersController
{
    public const REST_NAMESPACE = 'reach/v1';
    private const DEFAULT_LIMIT = 10;

    /**
     * Upper bound on how many members one response may carry. The find
     * page asks for the full set inside its distance cap (so the
     * client-side distance buttons have every in-range member to
     * narrow from), which is why this is comfortably above the
     * default: a single intergroup rarely has this many 12th-steppers
     * within 20km, but the ceiling stops a pathological area string
     * from returning an unbounded list.
     */
    private const MAX_LIMIT = 50;

    /**
     * Hard ceiling on the max-distance cutoff a caller may request, in
     * kilometres. The find page only ever asks for 20; this guards the
     * endpoint against an arbitrarily large cap being passed directly.
     */
    private const MAX_DISTANCE_KM = 100.0;

    /**
     * Searches one signed-in viewer may run per window, and the window.
     *
     * This is the only endpoint that hands out members' phone numbers,
     * up to {@see MAX_LIMIT} of them at a time and out to
     * {@see MAX_DISTANCE_KM}. Without a ceiling, a single valid session
     * can walk a list of place names and copy the intergroup's entire
     * directory — every search audited, and none of them refused.
     * Auditing answers "who saw this" after the fact; it does not stop
     * the copying, and a session that has just been withdrawn is
     * precisely the one likely to be doing it.
     *
     * The cap is drawn well above real use. A 12th-stepper working a
     * call tries a postcode, widens it, perhaps tries the next town —
     * a handful of searches. Sixty an hour leaves that untouched while
     * turning a directory sweep into something that takes days and
     * leaves an obvious trail.
     *
     * Keyed on the viewer, not the IP: the IP caveat in
     * {@see RateLimiter} applies here as much as at sign-in, and behind
     * a shared edge an IP cap would penalise a whole intergroup for one
     * abuser. A session is the thing being abused, so a session is what
     * is limited.
     */
    private const SEARCH_MAX = 60;
    private const SEARCH_WINDOW = 60 * 60;

    /**
     * Fields counted as a personal-data view when a member appears in
     * a results set. `area` (geographic area string) and `accepts`
     * (gender filter) are deliberately *not* in this list: they are
     * selection criteria the caller already supplied, not personal
     * data we expose to them, so logging them under GDPR audit would
     * misrepresent what the visitor actually saw. Personal email is
     * also not exposed by Reach — the contact methods surfaced to a
     * viewer are the two phone numbers — so it isn't audited here
     * either.
     *
     * `preferred_contact` is not audited on its own: it is a property
     * of the numbers already logged (which of them to ring), not a
     * further piece of personal data, and a row saying a viewer saw
     * "Mobile" without the number would tell a regulator nothing.
     */
    private const AUDITED_FIELDS = [
        'mobile_number',
    ];

    /**
     * Audited in addition to {@see AUDITED_FIELDS}, but only for the
     * members who actually have a landline.
     *
     * Unlike the mobile — which every member is expected to carry, and
     * which is logged whether or not the stored value happens to be
     * blank — a landline is the exception. Logging it for every member
     * would double the audit volume of a search while recording an
     * exposure that never happened, and "who saw this number" is the
     * question these rows exist to answer.
     */
    private const AUDITED_LANDLINE_FIELD = 'landline_number';

    public function __construct(
        private readonly NearestMembersResolver $resolver,
        private readonly AuditLogger $auditLogger,
        private readonly CurrentSession $session,
        private readonly CallAttemptRepository $callAttempts,
        private readonly ResponsivenessScorer $scorer,
        private readonly AttemptTokenMinter $attemptTokens,
        private readonly RateLimiter $rateLimiter,
        private readonly SessionCsrf $csrf,
        private readonly ?TrainingMode $training = null,
    ) {
    }

    /**
     * Per-request cache for the viewer's audit-detail string. The
     * audit step calls {@see callerDetail()} once per response and
     * we want exactly one repository hit no matter how many members
     * the response contains.
     */
    private ?string $cachedCallerDetail = null;

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/nearest-members',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getNearest'],
                'permission_callback' => [$this, 'permissionCallback'],
                'args'                => [
                    'location' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                        'validate_callback' => static fn($v) => is_string($v) && trim($v) !== '',
                    ],
                    'accepts' => [
                        'type'              => 'array',
                        'required'          => false,
                        'items'             => ['type' => 'string'],
                        'default'           => [],
                        'sanitize_callback' => static function ($v) {
                            if (!is_array($v)) {
                                return [];
                            }
                            return array_values(array_filter(array_map(
                                static fn($item) => is_string($item) ? sanitize_text_field($item) : '',
                                $v
                            ), static fn($item) => $item !== ''));
                        },
                    ],
                    'limit' => [
                        'type'              => 'integer',
                        'required'          => false,
                        'default'           => self::DEFAULT_LIMIT,
                        'sanitize_callback' => 'absint',
                    ],
                    'max_km' => [
                        'type'              => 'number',
                        'required'          => false,
                        'default'           => null,
                        'sanitize_callback' => static function ($v) {
                            if ($v === null || $v === '') {
                                return null;
                            }
                            return (float) $v;
                        },
                        'validate_callback' => static function ($v) {
                            if ($v === null || $v === '') {
                                return true;
                            }
                            return is_numeric($v) && (float) $v > 0;
                        },
                    ],
                ],
            ]
        );

        // Lightweight introspection route used by the find page to
        // decide whether to redirect to /reach/signin.
        register_rest_route(
            self::REST_NAMESPACE,
            '/session',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getSession'],
                'permission_callback' => '__return_true',
                'args'                => [],
            ]
        );
    }

    public function permissionCallback(): bool|WP_Error
    {
        $session = $this->session->get() ?? $this->trainingSession();
        if ($session === null) {
            return new WP_Error(
                'reach_not_authenticated',
                'Sign in to use Reach.',
                ['status' => 401]
            );
        }

        return true;
    }

    public function getNearest(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $training = $this->trainingSession() !== null ? $this->training : null;
        $session = $this->session->get() ?? $this->trainingSession();
        if ($session === null) {
            // permissionCallback already required one; guard against it
            // lapsing between the two checks.
            return new WP_Error('reach_not_authenticated', 'Session expired.', ['status' => 401]);
        }

        if ($this->rateLimiter->overLimit('search:' . $session->email, self::SEARCH_MAX, self::SEARCH_WINDOW)) {
            return new WP_Error(
                'reach_rate_limited',
                'Too many searches in a short time. Please wait a little while and try again.',
                ['status' => 429],
            );
        }

        $location = (string) $request->get_param('location');
        $accepts  = (array) $request->get_param('accepts');
        $limit    = min(self::MAX_LIMIT, max(1, (int) $request->get_param('limit')));

        $maxKmParam = $request->get_param('max_km');
        $maxKm = ($maxKmParam === null || $maxKmParam === '')
            ? null
            : min(self::MAX_DISTANCE_KM, max(0.0, (float) $maxKmParam));

        // The find page surfaces nearby members who fall outside the
        // caller's gender preference as well as those who match it,
        // ordered by distance then preference, so include-non-preferred
        // is on. The non-matching members are tagged (not preferred) in
        // the projected response rather than dropped.
        $resolver = $training !== null ? $training->resolver : $this->resolver;
        $result = $resolver->resolve($location, $accepts, $limit, $maxKm, true);

        if (!$result->resolved) {
            return new WP_Error(
                'reach_unresolvable_location',
                sprintf('Could not find the location "%s". Try a postcode or area name.', $result->unresolvedLocation ?? ''),
                ['status' => 422]
            );
        }

        // Made-up people: no personal data was seen, so there is nothing
        // to audit.
        if ($training === null) {
            $this->auditExposure($result->members);
        }

        return rest_ensure_response($this->projectResponse($result, $session, $training));
    }

    /**
     * The session of somebody signed in to train, when this controller
     * can serve them; null otherwise, which every caller treats as
     * nobody signed in.
     */
    private function trainingSession(): ?Session
    {
        return $this->training !== null ? $this->session->training() : null;
    }

    public function getSession(WP_REST_Request $request): WP_REST_Response
    {
        $session = $this->session->get() ?? $this->trainingSession();
        if ($session === null) {
            return new WP_REST_Response(['authenticated' => false], 200);
        }

        // This endpoint hands out the token every cookie-authenticated write
        // must present, so who may read it is the whole basis of the
        // defence. The old comment here reasoned that "a cross-site caller
        // cannot read the response" — true of a genuinely cross-*site*
        // caller, whose request the SameSite=Lax cookie never reaches, and
        // untrue of a sibling subdomain, which is same-site for the cookie
        // and gets Access-Control-Allow-Credentials from core's CORS
        // headers. See SameOriginOnly.
        //
        // Answered as an unauthenticated session rather than an error: a
        // caller who should not have the token learns nothing from this
        // beyond what it would learn by not being signed in.
        if (!SameOriginOnly::allows($request)) {
            return new WP_REST_Response(['authenticated' => false], 200);
        }

        return new WP_REST_Response([
            'authenticated' => true,
            'email'         => $session->email,
            'provider'      => $session->provider,
            'expires_at'    => $session->expiresAt,
            // Signed in to practise on made-up data; see TrainingMode.
            'training'      => $this->session->get() === null,
            // The token this session's writes must present.
            'token'         => $this->csrf->mint($session),
        ], 200);
    }

    /**
     * @return array{count: int, members: array<int, array<string, mixed>>}
     */
    private function projectResponse(ResolutionResult $result, Session $session, ?TrainingMode $training): array
    {
        $now = time();
        $viewerEmail = $session->email;

        // Pull recent attempts in one query, score in PHP. The query is
        // bounded by the current result-set's member ids, so it stays
        // small even on a busy install.
        $memberIds = array_map(
            static fn(ScoredMember $sm): int => $sm->member->getId(),
            $result->members,
        );
        if ($training !== null) {
            // The directory says what each training member shows, so that
            // every badge appears; real call attempts are never read.
            $badges = [];
            foreach ($memberIds as $id) {
                $badges[$id] = $training->directory->badgeFor($id);
            }
        } else {
            $recentAttempts = $this->callAttempts->forMembersSince(
                $memberIds,
                ResponsivenessScorer::LOOKBACK_SECONDS,
                $now,
            );
            $badges = $this->scorer->scoreMany($memberIds, $recentAttempts);
        }

        $members = array_map(
            function (ScoredMember $scored) use ($badges, $viewerEmail, $now): array {
                $m = $scored->member;
                $id = $m->getId();
                return [
                    'id'                => $id,
                    'anonymous_name'    => $m->getAnonymousName(),
                    // For a pipe-separated member (e.g. "Kingswood|Hanham"),
                    // surface only the entry that drove the match — that's
                    // the area the reported distance refers to, and it
                    // avoids leaking the separator-as-data into the UI.
                    // Single-area members fall back to the raw field, so
                    // their behaviour is unchanged.
                    'area'              => $scored->matchedArea ?? $m->getArea(),
                    'accepts'           => $m->getAccepts(),
                    'has_transport'     => $m->hasTransport(),
                    'availability'      => array_map(
                        static fn (Availability $time): string => $time->label(),
                        $m->getAvailability()
                    ),
                    'preferred'         => $scored->preferred,
                    'mobile_number'     => $m->getMobileNumber(),
                    'landline_number'   => $m->getLandlineNumber(),
                    // Which of the two numbers to ring, as the enum's
                    // own value ("Mobile" / "Landline"). A member with
                    // no landline is always "Mobile" — the invariant
                    // lives in PreferredContact, not here — so the find
                    // page can order the call buttons off this field
                    // without re-deciding the empty case.
                    'preferred_contact' => $m->getPreferredContact()->value,
                    'distance_km'       => round($scored->distanceKm, 1),
                    'responsiveness'    => $badges[$id] ?? null,
                    // Bind a token so the find-page can log an outcome
                    // for *this* member without re-fetching the list.
                    'attempt_token'     => $viewerEmail !== ''
                        ? $this->attemptTokens->mint($viewerEmail, $id, $now)
                        : null,
                ];
            },
            $result->members
        );

        return [
            'count' => count($members),
            'members' => $members,
        ];
    }

    /**
     * @param array<int, ScoredMember> $members
     */
    private function auditExposure(array $members): void
    {
        $detail = $this->callerDetail();

        foreach ($members as $scored) {
            $fields = self::AUDITED_FIELDS;
            if (trim($scored->member->getLandlineNumber()) !== '') {
                $fields[] = self::AUDITED_LANDLINE_FIELD;
            }

            $this->auditLogger->logBatch(
                AuditLogger::ACTION_VIEW,
                AuditLogger::ENTITY_MEMBER,
                $scored->member->getId(),
                $fields,
                $detail
            );
        }
    }

    /**
     * Build the audit-detail string identifying the viewer of this
     * exposure.
     *
     * The viewer is the logged-in Reach user who ran the search
     * (typically a 12th-stepper, but not necessarily — an intergroup
     * officer, or any member without the 12th-stepper flag, can also
     * reach this endpoint). We therefore do not gate on
     * {@see Member::isTwelfthStepper()}: any member record with a
     * non-empty anonymous name is named in the audit row. This is the
     * same policy as
     * {@see CallAttemptController::callerDetail()}, so a single
     * person appears under the same identifier across the
     * "search → call placed" lifecycle.
     *
     * Format: `caller:<anonymous name>#<member id>` when the viewer
     * resolves to a member record, or `caller:unknown` otherwise.
     * Scrutiny's audit admin parses this shape and renders
     * "Caller: <name>" with the name linked to that member's edit
     * page. The raw email is never written — Scrutiny's contract
     * forbids raw PII in `detail`.
     *
     * Cached per-request: the audit step logs one row per result
     * member and we want exactly one repository hit no matter how
     * many members the response contains.
     */
    private function callerDetail(): string
    {
        if ($this->cachedCallerDetail !== null) {
            return $this->cachedCallerDetail;
        }

        $caller = 'unknown';

        // The member CurrentSession already resolved to authorise this
        // request — asking the repository again would be a second
        // lookup for an answer we hold, and would let the audit row
        // name a different member than the one access was granted to.
        $member = $this->session->member();
        if ($member !== null) {
            $name = trim($member->getAnonymousName());
            if ($name !== '') {
                $caller = sprintf('%s#%d', $name, $member->getId());
            }
        }

        return $this->cachedCallerDetail = sprintf('caller:%s', $caller);
    }
}
