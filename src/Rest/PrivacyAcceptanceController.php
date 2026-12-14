<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Core\RateLimiter;
use Reach\Responders\Actor;
use Reach\Responders\PrivacyInvitations;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Scrutiny\Privacy\PersonalDataFields;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_ensure_response;

/**
 * Record a responder pressing "I accept" on the page their email linked to.
 *
 *   POST /reach/v1/privacy-acceptance { "token": "...", "policy": "..." }
 *
 * Public: the responder is usually not certified yet, so cannot sign in. The
 * emailed token is the proof of who they are, and there is no cookie for
 * another site to borrow. `policy` is the fingerprint of the wording that was
 * on the page, so nobody is recorded as accepting a version they did not see.
 */
final class PrivacyAcceptanceController
{
    public const NAMESPACE = 'reach/v1';

    /** Attempts allowed per address, and over how many seconds. */
    private const MAX = 20;
    private const WINDOW = 300;

    public function __construct(
        private readonly PrivacyInvitations $invitations,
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

        register_rest_route(self::NAMESPACE, '/privacy-acceptance', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'accept'],
            // Public by design; the token is checked in the callback.
            'permission_callback' => '__return_true',
            'args'                => ['token' => $text, 'policy' => $text],
        ]);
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

        if (!$this->invitations->accept($member, $policy)) {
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
                'Accepted privacy policy version %s from an emailed link',
                mb_substr($policy->getVersion(), 0, 40, 'UTF-8')
            ))
        );

        return rest_ensure_response(['accepted' => true]);
    }
}
