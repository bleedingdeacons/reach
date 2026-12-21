<?php

declare(strict_types=1);

namespace Reach\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Core\RateLimiter;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCsrf;
use Reach\Training\TrainingMode;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function current_datetime;
use function register_rest_route;

/**
 * REST: the training rota, for somebody signed in to train.
 *
 * The same three routes as Trusted's member-facing sign-up
 * (`trusted/v1/signup/...`), with the same requests and answers, under
 * `reach/v1/training`. The shifts page is pointed here instead of at Trusted
 * for a trainee and otherwise runs unchanged, so they practise on what they
 * will use.
 *
 *   GET    /training/signup/shifts/{date}  a day's shifts
 *   POST   /training/signup                book {rota_ids: [...]}
 *   DELETE /training/signup/{rota}         unbook one
 *
 * Only a trainee is served. Everybody else is refused: the real rota is
 * Trusted's, and a certified responder booking a made-up shift by mistake
 * would believe they were covering one.
 */
final class TrainingRotaController
{
    public const REST_NAMESPACE = 'reach/v1';

    /** Reads and writes one trainee may make an hour; far above real use. */
    private const MAX = 600;
    private const WINDOW = 60 * 60;

    public function __construct(
        private readonly TrainingMode $training,
        private readonly CurrentSession $session,
        private readonly SessionCsrf $csrf,
        private readonly RateLimiter $rateLimiter,
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/training/signup/shifts/(?P<date>\d{4}-\d{2}-\d{2})', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'shifts'],
            'permission_callback' => [$this, 'canRead'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/training/signup', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'book'],
            'permission_callback' => [$this, 'canWrite'],
            'args'                => [
                'rota_ids' => [
                    'type'     => 'array',
                    'required' => true,
                    'items'    => ['type' => 'integer'],
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/training/signup/(?P<rota>\d+)', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [$this, 'unbook'],
            'permission_callback' => [$this, 'canWrite'],
        ]);
    }

    public function canRead(): bool|WP_Error
    {
        if ($this->session->training() === null) {
            return $this->session->get() !== null
                ? new WP_Error('reach_not_training', 'The training rota is only for responders in training.', ['status' => 403])
                : new WP_Error('reach_not_authenticated', 'Sign in to use Reach.', ['status' => 401]);
        }

        if ($this->overLimit()) {
            return new WP_Error(
                'reach_rate_limited',
                'Too many requests in a short time. Please wait a little while and try again.',
                ['status' => 429],
            );
        }

        return true;
    }

    /** A write is cookie-authenticated, so it must carry the session's token. */
    public function canWrite(WP_REST_Request $request): bool|WP_Error
    {
        $allowed = $this->canRead();
        if ($allowed !== true) {
            return $allowed;
        }

        $session = $this->session->training();
        if ($session === null || !$this->csrf->verify($request, $session)) {
            return new WP_Error(
                'reach_invalid_session_token',
                'That request could not be verified. Please reload the page and try again.',
                ['status' => 403],
            );
        }

        return true;
    }

    public function shifts(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $trainee = $this->session->trainee();
        if ($trainee === null) {
            return self::unauthorised();
        }

        return new WP_REST_Response(
            $this->training->rota->forDate((string) $request->get_param('date'), $trainee, self::today())
        );
    }

    public function book(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $trainee = $this->session->trainee();
        if ($trainee === null) {
            return self::unauthorised();
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->get_param('rota_ids')),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return new WP_Error('reach_invalid', 'Select at least one shift.', ['status' => 400]);
        }

        return new WP_REST_Response($this->training->rota->book($trainee, $ids, self::today()), 201);
    }

    public function unbook(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $trainee = $this->session->trainee();
        if ($trainee === null) {
            return self::unauthorised();
        }

        $rotaId = (int) $request->get_param('rota');
        if (!$this->training->rota->unbook($trainee, $rotaId, self::today())) {
            return new WP_Error('reach_not_assigned', 'You are not signed up for that shift.', ['status' => 404]);
        }

        return new WP_REST_Response(['removed' => true, 'rota_id' => $rotaId]);
    }

    /** Today in the site's timezone, as the shifts page counts days. */
    private static function today(): string
    {
        return current_datetime()->format('Y-m-d');
    }

    private function overLimit(): bool
    {
        $trainee = $this->session->trainee();

        return $trainee !== null
            && $this->rateLimiter->overLimit('training:' . $trainee->getId(), self::MAX, self::WINDOW);
    }

    private static function unauthorised(): WP_Error
    {
        return new WP_Error('reach_not_authenticated', 'Sign in to use Reach.', ['status' => 401]);
    }
}
