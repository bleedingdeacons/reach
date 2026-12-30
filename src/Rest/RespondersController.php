<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Core\RateLimiter;
use Reach\Responders\Actor;
use Reach\Responders\InvitationResult;
use Reach\Responders\PrivacyInvitations;
use Reach\Responders\ResponderDetails;
use Reach\Session\CurrentSession;
use Reach\Session\Session;
use Reach\Session\SessionCsrf;
use Reach\Training\TrainingMode;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Scrutiny\Privacy\PersonalDataFields;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_ensure_response;

/**
 * The telephone responders, and what a panellist may do for them.
 *
 * Endpoints
 * ---------
 *   GET  /reach/v1/responders                      everyone signed in
 *   GET  /reach/v1/responders/contacts/{ids}       everyone signed in
 *   POST /reach/v1/responders/{id}/call            everyone signed in
 *   POST /reach/v1/responders                      panellists
 *   POST /reach/v1/responders/{id}/certification   panellists
 *   POST /reach/v1/responders/{id}/privacy-email   panellists
 *
 * A responder is any member ticked as one, at any stage of training. Whether
 * the viewer is a panellist is read from their member record on each request, so
 * a panellist who loses the role loses these actions at once. Hiding the buttons
 * is a courtesy; the refusal here is the rule.
 *
 * Certification has to be written from a REST request. Scrutiny puts back the
 * old value on any other save by somebody without rights over it in WordPress.
 *
 * Audit
 * -----
 * Every row names the viewer, who is not a WordPress user. Scrutiny's own
 * tracker also logs each new member and changed field, without a name.
 */
final class RespondersController
{
    public const REST_NAMESPACE = 'reach/v1';

    /**
     * What a panellist may choose. None and Applied are where people start,
     * not something to put them back to.
     */
    public const CERTIFICATIONS = [
        ResponderCertification::InTraining,
        ResponderCertification::Pending,
        ResponderCertification::Certified,
        ResponderCertification::Suspended,
    ];

    private const HOUR = 60 * 60;

    /** A tap on the rota, where a mobile is used before a landline. */
    private const VIA_ROTA_CALL = 'rota-call';
    private const VIA_ROTA_TEXT = 'rota-text';

    /** Requests allowed per viewer per hour. */
    private const LIST_MAX = 60;
    private const CALL_MAX = 300;
    private const CONTACTS_MAX = 300;
    private const CREATE_MAX = 20;
    private const CERTIFY_MAX = 60;

    /** Responders whose numbers can be asked for at once: far more than a day has shifts. */
    private const CONTACTS_AT_ONCE = 50;

    /** Privacy emails allowed to any one responder per hour. */
    private const EMAIL_MAX = 3;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly MemberFactory $factory,
        private readonly MemberRevisor $revisor,
        private readonly PrivacyInvitations $invitations,
        private readonly CurrentSession $session,
        private readonly SessionCsrf $csrf,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLogger $auditLogger,
        private readonly ?TrainingMode $training = null,
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        // Not marked required: anything missing is reported along with the
        // rest, by ResponderDetails.
        $text = [
            'type'              => 'string',
            'required'          => false,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'validate_callback' => static fn ($v) => is_string($v),
        ];
        $id = [
            'type'              => 'integer',
            'required'          => true,
            'sanitize_callback' => 'absint',
            'validate_callback' => static fn ($v) => is_numeric($v) && (int) $v > 0,
        ];

        register_rest_route(self::REST_NAMESPACE, '/responders', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'index'],
            'permission_callback' => [$this, 'requireSession'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/responders', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'create'],
            'permission_callback' => [$this, 'requirePanellist'],
            'args'                => [
                'name'              => $text,
                'email'             => $text,
                'mobile'            => $text,
                'landline'          => $text,
                'preferred_contact' => $text,
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/responders/contacts/(?P<ids>\d+(?:,\d+)*)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'contacts'],
            'permission_callback' => [$this, 'requireSession'],
            'args'                => [
                'ids' => [
                    'type'              => 'string',
                    'required'          => true,
                    'validate_callback' => static fn ($v) => is_string($v)
                        && preg_match('/^\d+(?:,\d+)*$/D', $v) === 1,
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/responders/(?P<id>\d+)/call', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'call'],
            'permission_callback' => [$this, 'requireSession'],
            'args'                => [
                'id'  => $id,
                // How they were contacted. Left out by the Responders page,
                // which rings the number they prefer.
                'via' => [
                    'type'              => 'string',
                    'required'          => false,
                    'default'           => '',
                    'validate_callback' => static fn ($v) => in_array($v, ['', self::VIA_ROTA_CALL, self::VIA_ROTA_TEXT], true),
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/responders/(?P<id>\d+)/certification', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'certify'],
            'permission_callback' => [$this, 'requirePanellist'],
            'args'                => [
                'id'            => $id,
                'certification' => [
                    'type'              => 'string',
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => static fn ($v) => is_string($v)
                        && ResponderCertification::tryFrom($v) !== null,
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/responders/(?P<id>\d+)/privacy-email', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'sendPrivacyEmail'],
            'permission_callback' => [$this, 'requirePanellist'],
            'args'                => ['id' => $id],
        ]);
    }

    public function requireSession(WP_REST_Request $request): bool|WP_Error
    {
        $session = $this->session->get() ?? $this->trainingSession();
        if ($session === null) {
            return new WP_Error('reach_not_authenticated', 'Sign in to use Reach.', ['status' => 401]);
        }

        // The list is checked too, though it only reads: reading it writes
        // audit rows, and another site must not be able to cause those.
        if (!$this->csrf->verify($request, $session)) {
            return new WP_Error(
                'reach_invalid_session_token',
                'That request could not be verified. Please reload the page and try again.',
                ['status' => 403],
            );
        }

        return true;
    }

    public function requirePanellist(WP_REST_Request $request): bool|WP_Error
    {
        $allowed = $this->requireSession($request);
        if ($allowed !== true) {
            return $allowed;
        }

        if ($this->isTraining() || !$this->viewer()->isTelephonePanellist()) {
            return new WP_Error('reach_not_a_panellist', 'Only responder panellists can do that.', ['status' => 403]);
        }

        return true;
    }

    public function index(): WP_REST_Response|WP_Error
    {
        $viewer = $this->viewer();
        if ($this->overLimit('list', self::LIST_MAX)) {
            return self::tooMany();
        }

        $responders = $this->directory()->findTelephoneResponders();
        usort($responders, static fn (Member $a, Member $b): int => strnatcasecmp(
            $a->getAnonymousName(),
            $b->getAnonymousName()
        ));

        $isPanellist = $viewer->isTelephonePanellist();
        $rows = [];

        foreach ($responders as $member) {
            [$number, $field] = self::numberToRing($member);

            if ($number !== '' && !$this->isTraining()) {
                $this->auditLogger->log(
                    AuditLogger::ACTION_VIEW,
                    AuditLogger::ENTITY_MEMBER,
                    $member->getId(),
                    $field,
                    Actor::detail($viewer)
                );
            }

            $row = [
                'id'               => $member->getId(),
                'name'             => $member->getAnonymousName(),
                'number'           => $number,
                'certification'    => $member->getResponderCertification()->value,
                'privacy_accepted' => $member->isGdprAccepted(),
                'mine'             => $member->getAssignedPanellist() === $viewer->getId(),
            ];

            if ($isPanellist) {
                // Either one lets them sign in without a certification.
                $row['is_panellist']    = $member->isTelephonePanellist();
                $row['twelfth_stepper'] = $member->isTwelfthStepper();
            }

            $rows[] = $row;
        }

        return rest_ensure_response(['panellist' => $isPanellist, 'responders' => $rows]);
    }

    /**
     * The numbers of the responders named, for the rota.
     *
     * Trusted says who is on a shift but never how to reach them. Anyone who is
     * not a responder, or has no number, is left out of the answer.
     */
    public function contacts(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $viewer = $this->viewer();
        if ($this->overLimit('contacts', self::CONTACTS_MAX)) {
            return self::tooMany();
        }

        $ids = array_unique(array_map('intval', explode(',', (string) $request->get_param('ids'))));
        $contacts = [];

        foreach (array_slice($ids, 0, self::CONTACTS_AT_ONCE) as $id) {
            $member = $this->directory()->findById($id);
            if ($member === null || !$member->isTelephoneResponder()) {
                continue;
            }

            [$number, $field] = self::numberForRota($member);
            if ($number === '') {
                continue;
            }

            if (!$this->isTraining()) {
                $this->auditLogger->log(
                    AuditLogger::ACTION_VIEW,
                    AuditLogger::ENTITY_MEMBER,
                    $id,
                    $field,
                    Actor::detail($viewer)
                );
            }

            $contacts[] = [
                'id'       => $id,
                'number'   => $number,
                'can_text' => $field === PersonalDataFields::MOBILE_NUMBER,
            ];
        }

        return rest_ensure_response(['contacts' => $contacts]);
    }

    /** Record that the viewer tapped a responder's number. */
    public function call(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if ($this->overLimit('call', self::CALL_MAX)) {
            return self::tooMany();
        }

        $via = (string) $request->get_param('via');
        $isText = $via === self::VIA_ROTA_TEXT;

        $member = $this->responder($request);
        [$number, $field] = match (true) {
            $member === null => ['', ''],
            $via === ''      => self::numberToRing($member),
            default          => self::numberForRota($member),
        };
        if (
            $member === null
            || $number === ''
            || ($isText && $field !== PersonalDataFields::MOBILE_NUMBER)
        ) {
            return self::notFound();
        }

        // Nobody real was rung in training, so there is nothing to audit.
        if ($this->isTraining()) {
            return rest_ensure_response(['recorded' => true]);
        }

        $this->auditLogger->log(
            $isText ? AuditLogger::ACTION_MESSAGE : AuditLogger::ACTION_CALL,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            $field,
            Actor::detail($this->viewer(), $isText ? 'Text message tapped' : 'Number tapped')
        );

        return rest_ensure_response(['recorded' => true]);
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if ($this->overLimit('create', self::CREATE_MAX)) {
            return self::tooMany();
        }

        $details = ResponderDetails::check(
            (string) $request->get_param('name'),
            (string) $request->get_param('email'),
            (string) $request->get_param('mobile'),
            (string) $request->get_param('landline'),
            (string) $request->get_param('preferred_contact'),
        );

        if (is_array($details)) {
            return self::invalid($details);
        }

        // Reach knows people by their email address, so two members sharing
        // one could not both sign in.
        if ($this->memberWithEmail($details->email) !== null) {
            return self::invalid([
                'email' => 'Somebody with that email address is already on record. '
                    . 'If they should be a telephone responder, ask an administrator to set that.',
            ]);
        }

        // Amber keeps anonymous names unique in WordPress; so does this.
        foreach ($this->members->findAll() as $existing) {
            if (mb_strtolower(trim($existing->getAnonymousName())) === mb_strtolower($details->name)) {
                return self::invalid([
                    'name' => 'That name is already in use. Add an initial or something else to tell them apart.',
                ]);
            }
        }

        $viewer = $this->viewer();

        $saved = $this->members->save($this->factory->createNew(
            id: 0,
            anonymousName: $details->name,
            personalEmail: $details->email,
            mobileNumber: $details->mobile,
            landlineNumber: $details->landline,
            preferredContact: $details->preferredContact,
            telephoneResponder: true,
            assignedPanellist: $viewer->getId(),
        ));
        $member = $saved ? $this->memberWithEmail($details->email) : null;

        if ($member === null) {
            return self::notSaved();
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_CREATE,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            PersonalDataFields::ALL_FIELDS_SENTINEL,
            Actor::detail($viewer, 'Added as a telephone responder')
        );

        return new WP_REST_Response([
            'id'    => $member->getId(),
            'name'  => $member->getAnonymousName(),
            'email' => $this->invite($member, true)->value,
        ], 201);
    }

    public function certify(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if ($this->overLimit('certify', self::CERTIFY_MAX)) {
            return self::tooMany();
        }

        $member = $this->responder($request);
        if ($member === null) {
            return self::notFound();
        }

        $from = $member->getResponderCertification();
        $to   = ResponderCertification::tryFrom((string) $request->get_param('certification'));
        if (!in_array($to, self::CERTIFICATIONS, true)) {
            return new WP_Error('reach_invalid_certification', 'Choose a certification level.', ['status' => 400]);
        }

        if ($to === $from) {
            return rest_ensure_response(['certification' => $from->value]);
        }

        if ($from->isCertified() && $to === ResponderCertification::InTraining) {
            return new WP_Error(
                'reach_already_certified',
                'Somebody who is certified cannot go back to In Training.',
                ['status' => 409],
            );
        }

        if ($to->isCertified() && !$member->isGdprAccepted()) {
            return new WP_Error(
                'reach_privacy_not_accepted',
                'They need to accept the privacy policy before they can be certified.',
                ['status' => 409],
            );
        }

        $updated = $this->members->update($this->revisor->revise($member, responderCertification: $to));

        // Read back rather than trusted: other plugins can veto this field.
        $stored = $updated ? $this->members->findById($member->getId()) : null;
        if ($stored === null || $stored->getResponderCertification() !== $to) {
            return self::notSaved();
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_UPDATE,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            PersonalDataFields::RESPONDER_CERTIFICATION,
            Actor::detail($this->viewer(), sprintf('%s to %s', $from->label(), $to->label()))
        );

        return rest_ensure_response(['certification' => $to->value]);
    }

    public function sendPrivacyEmail(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $member = $this->responder($request);
        if ($member === null) {
            return self::notFound();
        }

        if ($member->isGdprAccepted()) {
            return new WP_Error(
                'reach_privacy_already_accepted',
                'They have already accepted the privacy policy.',
                ['status' => 409],
            );
        }

        if ($member->getPersonalEmail() === '') {
            return new WP_Error(
                'reach_no_email',
                'There is no email address on record for them.',
                ['status' => 409],
            );
        }

        if ($this->rateLimiter->overLimit('responders:email:' . $member->getId(), self::EMAIL_MAX, self::HOUR)) {
            return new WP_Error(
                'reach_rate_limited',
                'They have been sent that email several times already. Please leave it an hour.',
                ['status' => 429],
            );
        }

        return rest_ensure_response(['email' => $this->invite($member, false)->value]);
    }

    private function invite(Member $member, bool $justAdded): InvitationResult
    {
        $viewer = $this->viewer();
        $result = $this->invitations->send($member, $viewer, $justAdded);

        if ($result === InvitationResult::Sent) {
            $this->auditLogger->log(
                AuditLogger::ACTION_MESSAGE,
                AuditLogger::ENTITY_MEMBER,
                $member->getId(),
                PersonalDataFields::PERSONAL_EMAIL,
                Actor::detail($viewer, 'Privacy policy emailed')
            );
        }

        return $result;
    }

    /**
     * The number to ring, and the audit field it is.
     *
     * Their preferred one, or the other if that is blank.
     *
     * @return array{0: string, 1: string}
     */
    private static function numberToRing(Member $member): array
    {
        $mobile   = [trim($member->getMobileNumber()), PersonalDataFields::MOBILE_NUMBER];
        $landline = [trim($member->getLandlineNumber()), PersonalDataFields::LANDLINE_NUMBER];

        [$first, $second] = $member->getPreferredContact() === PreferredContact::Landline
            ? [$landline, $mobile]
            : [$mobile, $landline];

        return $first[0] !== '' ? $first : $second;
    }

    /**
     * The number the rota links to, and the audit field it is.
     *
     * Their mobile, as it can be rung or sent a text message. The landline
     * only when there is no mobile.
     *
     * @return array{0: string, 1: string}
     */
    private static function numberForRota(Member $member): array
    {
        $mobile = trim($member->getMobileNumber());

        return $mobile !== ''
            ? [$mobile, PersonalDataFields::MOBILE_NUMBER]
            : [trim($member->getLandlineNumber()), PersonalDataFields::LANDLINE_NUMBER];
    }

    /** The responder a route names; null for anyone who is not one. */
    private function responder(WP_REST_Request $request): ?Member
    {
        $member = $this->directory()->findById((int) $request->get_param('id'));

        return $member !== null && $member->isTelephoneResponder() ? $member : null;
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

    /** The signed-in member. Every route has checked there is one. */
    private function viewer(): Member
    {
        return $this->session->member()
            ?? ($this->isTraining() ? $this->session->trainee() : null)
            ?? throw new \LogicException('No signed-in member: a permission check was missed.');
    }

    /**
     * Where responders are read from: the made-up directory for somebody
     * signed in to train, Unity for everybody else.
     */
    private function directory(): MemberRepository
    {
        return $this->isTraining() && $this->training !== null
            ? $this->training->directory
            : $this->members;
    }

    /**
     * Whether this request is from somebody signed in to train, whom this
     * controller serves from {@see TrainingMode}. Never true for a session
     * {@see CurrentSession::get()} accepts.
     */
    private function isTraining(): bool
    {
        return $this->trainingSession() !== null;
    }

    private function trainingSession(): ?Session
    {
        return $this->training !== null && $this->session->get() === null
            ? $this->session->training()
            : null;
    }

    private function overLimit(string $action, int $max): bool
    {
        return $this->rateLimiter->overLimit(
            'responders:' . $action . ':' . $this->viewer()->getId(),
            $max,
            self::HOUR
        );
    }

    /** @param array<string, string> $fields A message for each field that is wrong. */
    private static function invalid(array $fields): WP_Error
    {
        return new WP_Error(
            'reach_invalid_details',
            'Please check the details marked below.',
            ['status' => 422, 'fields' => $fields]
        );
    }

    private static function notFound(): WP_Error
    {
        return new WP_Error('reach_responder_not_found', 'That responder could not be found.', ['status' => 404]);
    }

    private static function notSaved(): WP_Error
    {
        return new WP_Error('reach_not_saved', 'That could not be saved. Please try again.', ['status' => 500]);
    }

    private static function tooMany(): WP_Error
    {
        return new WP_Error(
            'reach_rate_limited',
            'Too many requests. Please wait a while and try again.',
            ['status' => 429],
        );
    }
}
