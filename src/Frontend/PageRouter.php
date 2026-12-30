<?php

declare(strict_types=1);

namespace Reach\Frontend;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Responders\GroupChoices;
use Reach\Responders\PrivacyInvitations;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCsrf;

/**
 * Wire the Reach front-end pages into WordPress.
 *
 * Three routes are added via the rewrite API and dispatched through a
 * `template_redirect` handler:
 *
 *   - `/reach/` (the bare entry point) renders nothing — it just
 *     redirects to the right place based on sign-in status: signed-in
 *     visitors go to `/reach/find`, everyone else to `/reach/signin`.
 *   - `/reach/signin` and `/reach/find` render their templates. The
 *     handler short-circuits WordPress's normal template hierarchy
 *     (the page hasn't got a real WP_Post behind it) and renders one
 *     of the PHP templates in templates/ directly.
 *
 * The find page is session-gated: anyone hitting it without a valid
 * Reach session cookie is bounced to the sign-in page. The reverse
 * isn't enforced — landing on /reach/signin while already signed in
 * is harmless and the sign-in page itself nudges through to /find.
 *
 * A query var `reach_page` carries the chosen page through the
 * rewrite, which is cheaper than parsing $wp->request a second time.
 */
final class PageRouter
{
    public const QUERY_VAR = 'reach_page';
    public const SIGNIN_SLUG = 'reach/signin';
    public const FIND_SLUG = 'reach/find';
    public const HOME_SLUG = 'reach/home';
    public const SHIFTS_SLUG = 'reach/shifts';
    public const REQUEST_SLUG = 'reach/request';
    public const LOOKUP_SLUG = 'reach/lookup';
    public const RESET_SLUG = 'reach/reset';
    public const SET_PASSWORD_SLUG = 'reach/set-password';
    public const RESPONDERS_SLUG = 'reach/responders';
    public const NEW_RESPONDER_SLUG = 'reach/responders/new';
    public const PRIVACY_SLUG = 'reach/privacy';
    public const APPLY_SLUG = 'reach/apply';

    /**
     * Every page this router serves, including the bare entry point.
     * Anything else is left to WordPress.
     */
    public const PAGES = [
        'index', 'signin', 'home', 'find', 'shifts',
        'request', 'lookup', 'reset', 'set-password',
        'responders', 'new-responder', 'privacy', 'apply',
    ];

    /**
     * The pages that require a valid Reach session. The password
     * set/reset pages are deliberately absent: a signed-out member must
     * be able to reach them, or a forgotten password is unrecoverable.
     * So is the page an emailed link to the privacy policy opens: a new
     * responder is sent one before they can sign in. And so is the page for
     * applying to be one.
     */
    private const GATED_PAGES = [
        'home', 'find', 'shifts', 'request', 'lookup', 'responders', 'new-responder',
    ];

    /**
     * The gated pages somebody signed in to train may open. Each is served
     * from made-up data for them; see {@see \Reach\Training\TrainingMode}.
     * Any other gated page shows them the menu instead: Lookup and Request
     * reach real people, and adding a responder is for panellists.
     */
    private const TRAINING_PAGES = ['home', 'find', 'shifts', 'responders'];

    public function __construct(
        private readonly CurrentSession $session,
        private readonly SessionCsrf $csrf,
        private readonly PrivacyInvitations $invitations,
        private readonly GroupChoices $groupChoices,
    ) {
    }

    /** Option holding the plugin version the rewrite rules were last
     *  flushed for. When it lags REACH_VERSION the routes have changed
     *  (e.g. a new page slug) but the cached rewrite_rules haven't caught
     *  up yet — so flush once and record the new version. */
    private const REWRITE_VERSION_OPTION = 'reach_rewrite_version';

    public function register(): void
    {
        add_action('init', [self::class, 'addRewriteRules']);
        // Self-heal the cached rewrite rules after an update that added or
        // changed a route, without needing a manual permalink flush or a
        // full reactivate. Runs after addRewriteRules (priority 10) so the
        // rules are registered before the flush regenerates the cache.
        add_action('init', [self::class, 'maybeFlushRewriteRules'], 11);
        add_filter('query_vars', [self::class, 'addQueryVar']);
        add_action('template_redirect', [$this, 'renderPage']);
    }

    /**
     * Flush the rewrite rules once per plugin version. Cheap on the steady
     * state (a single option read); only does the heavier flush the first
     * request after the version changes.
     */
    public static function maybeFlushRewriteRules(): void
    {
        $current = defined('REACH_VERSION') ? REACH_VERSION : '';
        if (get_option(self::REWRITE_VERSION_OPTION) === $current) {
            return;
        }
        flush_rewrite_rules(false);
        update_option(self::REWRITE_VERSION_OPTION, $current, false);
    }

    public static function addRewriteRules(): void
    {
        // Bare entry point. Anchored to end so it never shadows the
        // /reach/signin and /reach/find rules above it.
        add_rewrite_rule('^reach/?$', 'index.php?' . self::QUERY_VAR . '=index', 'top');
        add_rewrite_rule('^reach/signin/?$', 'index.php?' . self::QUERY_VAR . '=signin', 'top');
        add_rewrite_rule('^reach/home/?$', 'index.php?' . self::QUERY_VAR . '=home', 'top');
        add_rewrite_rule('^reach/find/?$', 'index.php?' . self::QUERY_VAR . '=find', 'top');
        add_rewrite_rule('^reach/shifts/?$', 'index.php?' . self::QUERY_VAR . '=shifts', 'top');
        add_rewrite_rule('^reach/request/?$', 'index.php?' . self::QUERY_VAR . '=request', 'top');
        add_rewrite_rule('^reach/lookup/?$', 'index.php?' . self::QUERY_VAR . '=lookup', 'top');
        // Password sign-in support pages. Public (not session-gated): a
        // signed-out member must be able to reach them to set/reset a password.
        add_rewrite_rule('^reach/reset/?$', 'index.php?' . self::QUERY_VAR . '=reset', 'top');
        add_rewrite_rule('^reach/set-password/?$', 'index.php?' . self::QUERY_VAR . '=set-password', 'top');
        add_rewrite_rule('^reach/responders/?$', 'index.php?' . self::QUERY_VAR . '=responders', 'top');
        add_rewrite_rule('^reach/responders/new/?$', 'index.php?' . self::QUERY_VAR . '=new-responder', 'top');
        add_rewrite_rule('^reach/privacy/?$', 'index.php?' . self::QUERY_VAR . '=privacy', 'top');
        add_rewrite_rule('^reach/apply/?$', 'index.php?' . self::QUERY_VAR . '=apply', 'top');
    }

    /**
     * @param string[] $vars
     * @return string[]
     */
    public static function addQueryVar(array $vars): array
    {
        $vars[] = self::QUERY_VAR;
        return $vars;
    }

    public function renderPage(): void
    {
        $page = get_query_var(self::QUERY_VAR);
        if (!in_array($page, self::PAGES, true)) {
            return;
        }

        // Bare /reach/ — no template of its own. Send the visitor to
        // the right page based on whether they already hold a valid
        // Reach session: signed in → the finder, otherwise → sign-in.
        if ($page === 'index') {
            nocache_headers();
            wp_safe_redirect(home_url(self::landingPath($this->session->any() !== null)));
            exit;
        }

        // Tell WP this isn't a 404 — we're handling the request ourselves.
        status_header(200);
        nocache_headers();
        self::sendNoStore();

        // The policy somebody signed in has yet to accept, if there is one: they
        // have accepted none, or another version. Signing in to train counts: it
        // is a trainee's only chance to accept, and they cannot be certified
        // until they have.
        $member = $this->session->member() ?? $this->session->trainee();
        $policy = $this->invitations->awaiting($member);
        $isNewVersion = $member?->isGdprAccepted() ?? false;
        $isTraining = $this->session->isTraining();
        $template = self::templateFor($page, $this->session->isAuthenticated(), $policy !== null, $isTraining);

        // Both available inside the template. $sessionToken is the
        // anti-CSRF token this session's writes must present; the
        // templates hand it to their JS in window.REACH_CONFIG. Empty
        // when signed out, which is correct — the sign-in and password
        // templates make no authenticated writes.
        //
        // A trainee's session is passed only to the pages they are served,
        // so the public pages (sign-in, apply) treat them as signed out, as
        // the endpoints behind those pages do.
        $session = $isTraining && in_array($page, self::GATED_PAGES, true)
            ? $this->session->training()
            : $this->session->get();
        $sessionToken = $session !== null ? $this->csrf->mint($session) : '';
        // Decides what the responder pages offer. The REST endpoints check
        // it again for themselves.
        $isPanellist = $this->session->member()?->isTelephonePanellist() ?? false;
        // Says why somebody who was signed in is looking at the sign-in page.
        $isSuspended = $this->session->isSuspended();
        $invitations = $this->invitations;
        // Only the Apply page lists them, and reading them all is not free.
        $groups = $page === 'apply' ? $this->groupChoices->all() : [];
        require $template;
        exit;
    }

    /**
     * Forbid storing these responses, on top of what nocache_headers()
     * sends.
     *
     * A signed-in Reach page carries the member's email address and the
     * session's write token in its HTML, so a shared cache holding one
     * would hand it to the next viewer. WordPress covers this itself
     * from 6.8, where `no-store, private` were added to
     * nocache_headers() — but Reach supports 6.1, and on 6.1 to 6.7 that
     * header is only `no-cache, must-revalidate, max-age=0`, which
     * permits a store-then-revalidate cache to keep the body. Sending it
     * here makes the guarantee independent of the WordPress version
     * rather than of a default that changed recently.
     *
     * Harmless where core already does it: the same directives, sent
     * once, replacing core's header rather than appending to it.
     */
    private static function sendNoStore(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private');
    }

    /**
     * The template a page renders, given whether the visitor holds a
     * valid Reach session.
     *
     * Pure, and separated from {@see renderPage()} for the reason
     * {@see landingPath()} already is: everything after this in
     * renderPage() is `require` and `exit`, neither of which can run
     * inside a test, and the gating decision is the part worth
     * protecting.
     *
     * A gated page with no session renders the sign-in template *in
     * place* rather than bouncing through a redirect. The URL stays at
     * /reach/find, so after a successful sign-in the visitor lands back
     * where they meant to go without us threading a `?return_to` through
     * the OAuth flow.
     *
     * Somebody signed in who has yet to accept the current privacy policy is asked
     * to in the same way, in place, before any gated page.
     *
     * Somebody signed in to train is asked too, and then gets the training
     * pages, and the menu in place of any other gated page.
     *
     * The templates handle their own <html> shell so we don't pick up
     * theme chrome — Reach pages are intentionally standalone mobile
     * views, not theme-wrapped WordPress pages.
     */
    public static function templateFor(
        string $page,
        bool $isAuthenticated,
        bool $mustAcceptPolicy = false,
        bool $isTraining = false,
    ): string {
        if (in_array($page, self::GATED_PAGES, true)) {
            if (!$isAuthenticated && !$isTraining) {
                $page = 'signin';
            } elseif ($mustAcceptPolicy) {
                $page = 'accept-privacy';
            } elseif ($isTraining && !in_array($page, self::TRAINING_PAGES, true)) {
                $page = 'home';
            }
        }

        return match ($page) {
            'signin'        => REACH_PLUGIN_DIR . 'templates/signin.php',
            'home'          => REACH_PLUGIN_DIR . 'templates/home.php',
            'shifts'        => REACH_PLUGIN_DIR . 'templates/shifts.php',
            'request'       => REACH_PLUGIN_DIR . 'templates/request.php',
            'reset'         => REACH_PLUGIN_DIR . 'templates/reset.php',
            'set-password'  => REACH_PLUGIN_DIR . 'templates/set-password.php',
            'lookup'        => REACH_PLUGIN_DIR . 'templates/lookup.php',
            'responders'    => REACH_PLUGIN_DIR . 'templates/responders.php',
            'new-responder' => REACH_PLUGIN_DIR . 'templates/new-responder.php',
            'privacy'       => REACH_PLUGIN_DIR . 'templates/privacy.php',
            'apply'         => REACH_PLUGIN_DIR . 'templates/apply.php',
            'accept-privacy' => REACH_PLUGIN_DIR . 'templates/accept-privacy.php',
            default         => REACH_PLUGIN_DIR . 'templates/find.php',
        };
    }

    /**
     * The path the bare /reach/ entry point should land on, given
     * whether the visitor is signed in. Pure so the routing decision
     * can be tested without driving the full redirect/exit path.
     */
    public static function landingPath(bool $isAuthenticated): string
    {
        return $isAuthenticated ? '/reach/home' : '/reach/signin';
    }
}
