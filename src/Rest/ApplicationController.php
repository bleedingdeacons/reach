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
use Reach\Session\CurrentSession;
use Reach\Session\SessionCsrf;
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
 * Somebody applying to be a telephone responder with the Apply form, or being
 * recommended by somebody signed in. It is the same form.
 *
 *   POST /reach/v1/applications { "name", "mobile", "email", "group" }
 *
 * Who it is about is settled in this order:
 *
 *   1. A member with that name. If the mobile number and home group match as
 *      well, it is them; if not, the name is refused as already used.
 *   2. A member with that email address.
 *   3. Otherwise somebody new, who becomes a member who has Applied.
 *
 * A member whose certification is None moves to Applied, and one at any other
 * stage is left exactly as they are.
 *
 * Public, and nothing proves any of it belongs to whoever typed it, so:
 *
 *   - Somebody new is not verified, which keeps them out of Link and Monitor
 *     until somebody has checked who they are.
 *   - An existing member's own details are never changed from here. Changing
 *     their email address would let the sender sign in as them.
 *   - Only a name in use is ever given away. It is looked for first, so that
 *     sending one does not also tell whether an email address is a member's.
 *
 * Like any certification, this has to be written from a REST request; see
 * {@see RespondersController}.
 */
final class ApplicationController
{
    public const REST_NAMESPACE = 'reach/v1';

    /** Attempts allowed per person signed in, or per address, and over how many seconds. */
    private const MAX = 20;
    private const WINDOW = 60 * 60;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly MemberFactory $factory,
        private readonly MemberRevisor $revisor,
        private readonly GroupChoices $groups,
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
        // Not marked required: anything missing is reported along with the
        // rest, by ApplicationDetails.
        $text = [
            'type'              => 'string',
            'required'          => false,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'validate_callback' => static fn ($v) => is_string($v),
        ];

        register_rest_route(self::REST_NAMESPACE, '/applications', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'apply'],
            // Public by design: applicants cannot sign in.
            'permission_callback' => [$this, 'maySend'],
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

    /** Anyone may, but another site may not do it for them. */
    public function maySend(WP_REST_Request $request): bool|WP_Error
    {
        if (!SameOriginOnly::allows($request)) {
            return new WP_Error('reach_wrong_origin', 'Please apply from the Reach website.', ['status' => 403]);
        }

        // What somebody signed in sends is recorded in their name.
        $session = $this->session->get();
        if ($session !== null && !$this->csrf->verify($request, $session)) {
            return new WP_Error(
                'reach_invalid_session_token',
                'That request could not be verified. Please reload the page and try again.',
                ['status' => 403],
            );
        }

        return true;
    }

    public function apply(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $sender = $this->session->member();
        $who    = $sender !== null ? 'member:' . $sender->getId() : $this->rateLimiter->clientIp();

        if ($this->rateLimiter->overLimit('apply:' . $who, self::MAX, self::WINDOW)) {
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
            return self::invalid($details);
        }

        $namesakes = $this->membersNamed($details->name);
        $member    = $namesakes !== []
            ? self::samePerson($namesakes, $details)
            : $this->memberWithEmail($details->email);

        if ($namesakes !== [] && $member === null) {
            return self::invalid([
                'name' => 'That name is already in use. Add an initial or something else to tell them apart.',
            ]);
        }

        $saved = $member === null ? $this->add($details) : $this->markApplied($member, $details);

        if (!$saved) {
            return new WP_Error('reach_not_saved', 'That could not be saved. Please try again.', ['status' => 500]);
        }

        // Nothing here may depend on whether they were already a member.
        return rest_ensure_response(['received' => true]);
    }

    private function add(ApplicationDetails $details): bool
    {
        $saved = $this->members->save($this->factory->createNew(
            id: 0,
            anonymousName: $details->name,
            homeGroup: $details->groupId,
            personalEmail: $details->email,
            mobileNumber: $details->mobile,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Applied,
            verified: false,
        ));
        $member = $saved ? $this->memberWithEmail($details->email) : null;

        if ($member === null) {
            return false;
        }

        $this->audit(AuditLogger::ACTION_CREATE, $member, PersonalDataFields::ALL_FIELDS_SENTINEL);

        return true;
    }

    private function markApplied(Member $member, ApplicationDetails $details): bool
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

        $this->audit(
            AuditLogger::ACTION_UPDATE,
            $member,
            PersonalDataFields::RESPONDER_CERTIFICATION,
            // For whoever follows it up. Not which one: the log is not the place.
            strtolower(trim($member->getPersonalEmail())) !== $details->email
                ? ', giving a different email address'
                : ''
        );

        return true;
    }

    /** @return list<Member> */
    private function membersNamed(string $name): array
    {
        $name = mb_strtolower($name, 'UTF-8');

        return array_values(array_filter(
            $this->members->findAll(),
            static fn (Member $member): bool
                => mb_strtolower(trim($member->getAnonymousName()), 'UTF-8') === $name
        ));
    }

    /**
     * The one of $namesakes with the same mobile number and home group.
     *
     * @param list<Member> $namesakes
     */
    private static function samePerson(array $namesakes, ApplicationDetails $details): ?Member
    {
        foreach ($namesakes as $member) {
            if (
                $member->getHomeGroup() === $details->groupId
                && self::digits($member->getMobileNumber()) === self::digits($details->mobile)
            ) {
                return $member;
            }
        }

        return null;
    }

    /** A number's digits, so that 07700 900123 and +44 (0)7700 900123 are the same. */
    private static function digits(string $number): string
    {
        return (string) preg_replace('/^(?:00)?440?/', '0', (string) preg_replace('/\D/', '', $number));
    }

    /** @param array<string, string> $fields A message for each field that is wrong. */
    private static function invalid(array $fields): WP_Error
    {
        return new WP_Error(
            'reach_invalid_details',
            'Please check the marked details.',
            ['status' => 422, 'fields' => $fields]
        );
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

    /** Names the sender if they are signed in. Otherwise nothing has proved who they are. */
    private function audit(string $action, Member $member, string $field, string $note = ''): void
    {
        $sender = $this->session->member();

        $this->auditLogger->log(
            $action,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            $field,
            Actor::detail($sender, ($sender !== null ? 'Recommended' : 'Applied with the Apply form') . $note)
        );
    }
}
