<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Core\RateLimiter;
use Reach\Responders\Actor;
use Reach\Responders\PrivacyInvitations;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCsrf;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Scrutiny\Privacy\PersonalDataFields;
use Unity\Members\Interfaces\Member;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_ensure_response;

/**
 * Record somebody pressing "I accept" under the privacy policy.
 *
 *   POST /reach/v1/privacy-acceptance { "token": "...", "policy": "..." }
 *   POST /reach/v1/privacy-acceptance/signed-in { "policy": "..." }
 *
 * The first is for the page an email linked to. It is public, because the
 * responder is usually not certified yet and so cannot sign in. The emailed
 * token is the proof of who they are, and there is no cookie for another site
 * to borrow. The second is for somebody signed in, to train or for real, who
 * is asked before anything else.
 *
 * `policy` is the fingerprint of the wording that was on the page, so nobody
 * is recorded as accepting a version they did not see.
 *
 * Either way they are emailed a copy. `emailed` says whether that went: if it
 * did not, the acceptance still stands.
 */
final class PrivacyAcceptanceController
{
    public const REST_NAMESPACE = 'reach/v1';

    /** Attempts allowed per address, and over how many seconds. */
    private const MAX = 20;
    private const WINDOW = 300;

    public function __construct(
        private readonly PrivacyInvitations $invitations,
        private readonly CurrentSession $session,
        private readonly SessionCsrf $csrf,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        $text = [
            'type'              => 'string',
            'required'          => true,
            'sanitize_callback' => 'sanitize_text_field',
            'validate_callback' => static fn ($v) => is_string($v) && $v !== '',
        ];

        register_rest_route(self::REST_NAMESPACE, '/privacy-acceptance', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'accept'],
            // Public by design; the token is checked in the callback.
            'permission_callback' => '__return_true',
            'args'                => ['token' => $text, 'policy' => $text],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/privacy-acceptance/signed-in', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'acceptSignedIn'],
            'permission_callback' => [$this, 'requireSession'],
            'args'                => ['policy' => $text],
        ]);
    }

    public function requireSession(WP_REST_Request $request): bool|WP_Error
    {
        $session = $this->session->any();
        if ($session === null) {
            return new WP_Error('reach_not_authenticated', 'Sign in to use Reach.', ['status' => 401]);
        }

        if (!$this->csrf->verify($request, $session)) {
            return new WP_Error(
                'reach_invalid_session_token',
                'That request could not be verified. Please reload the page and try again.',
                ['status' => 403],
            );
        }

        return true;
    }

    public function acceptSignedIn(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $member = $this->session->member()
            ?? $this->session->trainee()
            ?? throw new \LogicException('No signed-in member: a permission check was missed.');

        // Pressed twice, or in two tabs. The first one stands, and one copy is enough.
        if ($member->isGdprAccepted() && $this->invitations->awaiting($member) === null) {
            return rest_ensure_response(['accepted' => true, 'emailed' => false]);
        }

        return $this->record($member, $request, 'when signing in');
    }

    public function accept(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if ($this->rateLimiter->overLimit('privacy:' . $this->rateLimiter->clientIp(), self::MAX, self::WINDOW)) {
            return new WP_Error(
                'reach_rate_limited',
                'Too many attempts. Please wait a few minutes and try again.',
                ['status' => 429],
            );
        }

        $member = $this->invitations->memberFor((string) $request->get_param('token'));
        if ($member === null) {
            return new WP_Error(
                'reach_invalid_privacy_link',
                'This link has been used or has expired. Please ask for a new one.',
                ['status' => 403],
            );
        }

        return $this->record($member, $request, 'from an emailed link');
    }

    /** @param string $how How they accepted, for the audit log. */
    private function record(Member $member, WP_REST_Request $request, string $how): WP_REST_Response|WP_Error
    {
        $policy = $this->invitations->policy();
        if (
            $policy === null
            || !hash_equals(PrivacyInvitations::fingerprint($policy), (string) $request->get_param('policy'))
        ) {
            return new WP_Error(
                'reach_policy_changed',
                'The privacy policy has changed since you opened this page. Please reload it and read it again.',
                ['status' => 409],
            );
        }

        $acceptedAt = gmdate('Y-m-d H:i:s');
        if (!$this->invitations->accept($member, $policy, $acceptedAt)) {
            return new WP_Error(
                'reach_not_saved',
                'That could not be saved. Please try again.',
                ['status' => 500],
            );
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_UPDATE,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            PersonalDataFields::GDPR_ACCEPTED,
            Actor::detail($member, sprintf(
                'Accepted privacy policy version %s %s',
                mb_substr($policy->getVersion(), 0, 40, 'UTF-8'),
                $how
            ))
        );

        $emailed = $this->invitations->sendCopy($member, $policy, $acceptedAt);
        if ($emailed) {
            $this->auditLogger->log(
                AuditLogger::ACTION_MESSAGE,
                AuditLogger::ENTITY_MEMBER,
                $member->getId(),
                PersonalDataFields::PERSONAL_EMAIL,
                Actor::detail($member, 'Copy of the accepted privacy policy emailed')
            );
        }

        return rest_ensure_response(['accepted' => true, 'emailed' => $emailed]);
    }
}
