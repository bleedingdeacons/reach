<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Core\RateLimiter;
use Reach\Responders\Actor;
use Reach\Responders\ApplicationDetails;
use Reach\Responders\GroupChoices;
use Reach\Responders\ResponderDetails;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Scrutiny\Privacy\PersonalDataFields;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\ResponderCertification;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_ensure_response;

/**
 * Somebody applying to be a telephone responder, from the sign-in page.
 *
 *   POST /reach/v1/applications { "name", "mobile", "email", "group" }
 *
 * Somebody new becomes a member who has Applied. A member is found by email
 * address: one whose certification is None moves to Applied, and one at any
 * other stage is left exactly as they are.
 *
 * Public, and nothing proves the email address belongs to whoever typed it, so:
 *
 *   - An existing member's own details are never changed from here.
 *   - The answer is the same whether or not they were already on record.
 *     Otherwise the form would tell anyone who asked who is a member.
 *
 * Like any certification, this has to be written from a REST request; see
 * {@see RespondersController}.
 */
final class ApplicationController
{
    public const NAMESPACE = 'reach/v1';

    /** Attempts allowed per address, and over how many seconds. */
    private const MAX = 20;
    private const WINDOW = 60 * 60;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly MemberFactory $factory,
        private readonly MemberRevisor $revisor,
        private readonly GroupChoices $groups,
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
        // Not marked required: anything missing is reported along with the
        // rest, by ApplicationDetails.
        $text = [
            'type'              => 'string',
            'required'          => false,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'validate_callback' => static fn ($v) => is_string($v),
        ];

        register_rest_route(self::NAMESPACE, '/applications', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'apply'],
            // Public by design: applicants cannot sign in.
            'permission_callback' => '__return_true',
            'args'                => [
                'name'   => $text,
                'mobile' => $text,
                'email'  => $text,
                'group'  => [
                    'type'              => 'integer',
                    'required'          => false,
                    'default'           => 0,
                    'sanitize_callback' => 'absint',
                    'validate_callback' => static fn ($v) => is_numeric($v),
                ],
            ],
        ]);
    }

    public function apply(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (!SameOriginOnly::allows($request)) {
            return new WP_Error('reach_wrong_origin', 'Please apply from the Reach website.', ['status' => 403]);
        }

        if ($this->rateLimiter->overLimit('apply:' . $this->rateLimiter->clientIp(), self::MAX, self::WINDOW)) {
            return new WP_Error(
                'reach_rate_limited',
                'Too many attempts. Please wait a while and try again.',
                ['status' => 429],
            );
        }

        $details = ApplicationDetails::check(
            (string) $request->get_param('name'),
            (string) $request->get_param('mobile'),
            (string) $request->get_param('email'),
            (int) $request->get_param('group'),
            $this->groups->all(),
        );

        if (is_array($details)) {
            return new WP_Error(
                'reach_invalid_details',
                'Please check the marked details.',
                ['status' => 422, 'fields' => $details]
            );
        }

        $member = $this->memberWithEmail($details->email);
        $saved  = $member === null ? $this->add($details) : $this->markApplied($member);

        if (!$saved) {
            return new WP_Error('reach_not_saved', 'That could not be saved. Please try again.', ['status' => 500]);
        }

        // Nothing here may depend on which of the two it was.
        return rest_ensure_response(['received' => true]);
    }

    private function add(ApplicationDetails $details): bool
    {
        $saved = $this->members->save($this->factory->createNew(
            id: 0,
            anonymousName: $this->unusedName($details->name),
            homeGroup: $details->groupId,
            personalEmail: $details->email,
            mobileNumber: $details->mobile,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Applied,
        ));
        $member = $saved ? $this->memberWithEmail($details->email) : null;

        if ($member === null) {
            return false;
        }

        $this->audit(AuditLogger::ACTION_CREATE, $member, PersonalDataFields::ALL_FIELDS_SENTINEL);

        return true;
    }

    private function markApplied(Member $member): bool
    {
        if ($member->getResponderCertification() !== ResponderCertification::None) {
            return true;
        }

        // Only a telephone responder has a certification, so they become one.
        $updated = $this->members->update($this->revisor->revise(
            $member,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Applied,
        ));

        // Read back rather than trusted: other plugins can veto this field.
        $stored = $updated ? $this->members->findById($member->getId()) : null;
        if ($stored?->getResponderCertification() !== ResponderCertification::Applied) {
            return false;
        }

        $this->audit(AuditLogger::ACTION_UPDATE, $member, PersonalDataFields::RESPONDER_CERTIFICATION);

        return true;
    }

    /**
     * $name, numbered if another member has it: "Nina", then "Nina (2)".
     *
     * Amber keeps anonymous names unique in WordPress. Refusing a taken one
     * here would tell a stranger which names are members', and by sending a
     * taken name with any email address, whether that address is one too.
     */
    private function unusedName(string $name): string
    {
        $taken = [];
        foreach ($this->members->findAll() as $member) {
            $taken[mb_strtolower(trim($member->getAnonymousName()), 'UTF-8')] = true;
        }

        $candidate = $name;
        for ($n = 2; isset($taken[mb_strtolower($candidate, 'UTF-8')]); $n++) {
            $suffix    = sprintf(' (%d)', $n);
            $candidate = mb_substr($name, 0, ResponderDetails::NAME_MAX - strlen($suffix), 'UTF-8') . $suffix;
        }

        return $candidate;
    }

    /**
     * Asked before and after saving, so the answer is not the same twice.
     *
     * @phpstan-impure
     */
    private function memberWithEmail(string $email): ?Member
    {
        return $this->members->findByEmail($email);
    }

    /** No caller is named: nothing has proved who they are. */
    private function audit(string $action, Member $member, string $field): void
    {
        $this->auditLogger->log(
            $action,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            $field,
            Actor::detail(null, 'Applied from the sign-in page')
        );
    }
}
