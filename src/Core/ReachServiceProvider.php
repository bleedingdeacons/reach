<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

use Guardian\Jwt\JwtVerifier;
use Guardian\ProviderRegistry;
use Guardian\Providers\AppleProvider;
use Guardian\Providers\FacebookProvider;
use Guardian\Providers\GoogleProvider;
use Guardian\Providers\MicrosoftProvider;
use Psr\Container\ContainerInterface;
use Reach\Admin\CallAttemptsPage;
use Reach\Admin\CallRequestsPage;
use Reach\Admin\MemberSearchPage;
use Reach\Admin\SettingsPage;
use Reach\Auth\PasswordAuthenticator;
use Unity\Auth\Interfaces\PasswordCredentialRepository;
use Reach\Auth\PasswordPolicy;
use Reach\Auth\PasswordResetMailer;
use Reach\Auth\StateStore;
use Reach\CallAttempts\AttemptTokenMinter;
use Reach\CallAttempts\CallAttemptRepository;
use Reach\CallAttempts\ResponsivenessScorer;
use Reach\CallAttempts\WpdbCallAttemptRepository;
use Reach\CallRequests\CallRequestMailer;
use Reach\CallRequests\CallRequestRepository;
use Reach\CallRequests\WpdbCallRequestRepository;
use Reach\Frontend\PageRouter;
use Reach\Geocoding\Geocoder;
use Reach\Geocoding\PostcodesIoGeocoder;
use Reach\Resolution\NearestMembersResolver;
use Reach\Responders\GroupChoices;
use Reach\Responders\PrivacyInvitationMailer;
use Reach\Responders\PrivacyInvitations;
use Reach\Rest\ApplicationController;
use Reach\Rest\CallAttemptController;
use Reach\Rest\CallRequestController;
use Reach\Rest\NearestMembersController;
use Reach\Rest\OAuthController;
use Reach\Rest\PasswordAuthController;
use Reach\Rest\PrivacyAcceptanceController;
use Reach\Rest\RespondersController;
use Reach\Rest\TrainingRotaController;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCookie;
use Reach\Session\SessionCsrf;
use Reach\Session\SessionRevocationList;
use Reach\Training\TrainingBookings;
use Reach\Training\TrainingDirectory;
use Reach\Training\TrainingGeocoder;
use Reach\Training\TrainingMode;
use Reach\Training\TrainingRota;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Unity\Core\Interfaces\Container;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\Interfaces\MemberViewFactory;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicyRepository;

/**
 * Register Reach services into Unity's container.
 *
 * The OAuth providers are assembled into a ProviderRegistry so the OAuth
 * controller can look one up by name. It and the JWT verifier are
 * registered under Reach's own ids ({@see self::PROVIDER_REGISTRY},
 * {@see self::JWT_VERIFIER}), never under Guardian's class names: this is
 * Unity's container, shared with every other plugin that uses Guardian,
 * and the last to register a class name wins it. Until 3.1.1 Fellowship
 * did, and Reach signed people in with Fellowship's Google client. The
 * Geocoder is bound by interface so a test fake or
 * alternative implementation can be slotted in without touching the
 * resolver.
 */
final class ReachServiceProvider
{
    /** Reach's Guardian provider registry, read from Reach's Settings. */
    public const PROVIDER_REGISTRY = 'reach.guardian.providers';

    /** Reach's Guardian ID-token verifier, logging to Reach's channel. */
    public const JWT_VERIFIER = 'reach.guardian.jwt';

    public function register(Container $container): void
    {
        // Core helpers.
        $container->register(Settings::class, fn() => new Settings());
        $container->register(SessionCookie::class, fn() => new SessionCookie());
        $container->register(SessionRevocationList::class, fn() => new SessionRevocationList());
        $container->register(SessionCsrf::class, fn() => new SessionCsrf());
        // CurrentSession takes the member repository because a signed
        // cookie is not on its own an authorisation — see that class.
        $container->register(CurrentSession::class, fn(ContainerInterface $c) => new CurrentSession(
            $c->get(SessionCookie::class),
            $c->get(MemberRepository::class),
            $c->get(SessionRevocationList::class),
        ));
        $container->register(StateStore::class, fn() => new StateStore());
        // Guardian's verifier, logging to Reach's channel and fetching key
        // sets as Reach.
        $container->register(self::JWT_VERIFIER, fn() => new JwtVerifier(UserAgent::plugin(), 'reach'));

        // Providers, from the Guardian library. Settings is the
        // CredentialStore they read client ids and secrets from. Built
        // inside the registry rather than registered one by one, so no
        // other plugin's registration can stand in for one of them.
        $container->register(self::PROVIDER_REGISTRY, function (ContainerInterface $c) {
            $settings = $c->get(Settings::class);
            $verifier = $c->get(self::JWT_VERIFIER);
            $registry = new ProviderRegistry();
            $registry->register(new GoogleProvider($settings, $verifier, UserAgent::plugin()));
            $registry->register(new MicrosoftProvider($settings, $verifier, UserAgent::plugin()));
            $registry->register(new AppleProvider($settings, $verifier));
            $registry->register(new FacebookProvider($settings, $verifier, UserAgent::plugin()));
            return $registry;
        });

        // Email + password sign-in (the second auth path alongside OAuth).
        //
        // The credential store is Unity's, and is deliberately not
        // registered here. Reach used to bind its own implementation over
        // its own wp_reach_credentials table, and Fellowship did the same
        // over its own — so a member who set a password in one could not
        // sign into the other with it, and a reset in one left the other
        // stale with nothing to say so. A member has one password.
        //
        // Unity declares the contract and binds nothing to it, as it
        // does for every repository; tsml-for-unity supplies the
        // implementation, into the same container this provider writes
        // into. PasswordAuthenticator below resolves it unchanged.
        $container->register(PasswordResetMailer::class, fn() => new PasswordResetMailer());
        $container->register(PasswordPolicy::class, fn() => new PasswordPolicy());
        $container->register(PasswordAuthenticator::class, fn(ContainerInterface $c) => new PasswordAuthenticator(
            $c->get(PasswordCredentialRepository::class),
            $c->get(MemberRepository::class),
            $c->get(PasswordResetMailer::class),
            $c->get(PasswordPolicy::class),
        ));

        // Call-attempt logging & responsiveness signal.
        $container->register(AttemptTokenMinter::class, fn() => new AttemptTokenMinter());
        $container->register(ResponsivenessScorer::class, fn() => new ResponsivenessScorer());
        $container->register(CallAttemptRepository::class, function () {
            global $wpdb;
            return new WpdbCallAttemptRepository($wpdb);
        });

        // Out-of-hours callback requests.
        $container->register(CallRequestRepository::class, function () {
            global $wpdb;
            return new WpdbCallRequestRepository($wpdb);
        });
        $container->register(CallRequestMailer::class, fn(ContainerInterface $c) => new CallRequestMailer(
            $c->get(Settings::class),
        ));

        // Geocoder + nearest-members resolver. The Geocoder interface
        // binds to the postcodes.io implementation; a test fake or a
        // future Google fallback can be slotted in without touching
        // the resolver. The configured place bias (a postcode or area
        // name) is read from Settings here and passed in; the geocoder
        // resolves it lazily on first place-name lookup so admins
        // without a bias configured pay no startup cost.
        $container->register(Geocoder::class, fn(ContainerInterface $c) => new PostcodesIoGeocoder(
            $c->get(Settings::class)->getPlaceBias(),
        ));
        $container->register(NearestMembersResolver::class, fn(ContainerInterface $c) => new NearestMembersResolver(
            $c->get(MemberRepository::class),
            $c->get(Geocoder::class),
        ));

        // Training: what an In Training responder is shown in place of real
        // members and the real rota. See TrainingMode. The directory is
        // made up and read-only; only each trainee's own bookings are kept.
        $container->register(TrainingDirectory::class, fn() => new TrainingDirectory());
        $container->register(TrainingBookings::class, fn() => new TrainingBookings());
        $container->register(TrainingMode::class, function (ContainerInterface $c) {
            $directory = $c->get(TrainingDirectory::class);
            return new TrainingMode(
                $directory,
                new NearestMembersResolver(
                    $directory,
                    new TrainingGeocoder($c->get(Geocoder::class), TrainingDirectory::places()),
                ),
                new TrainingRota($directory, $c->get(TrainingBookings::class)),
            );
        });
        $container->register(TrainingRotaController::class, fn(ContainerInterface $c) => new TrainingRotaController(
            $c->get(TrainingMode::class),
            $c->get(CurrentSession::class),
            $c->get(SessionCsrf::class),
            $c->get(RateLimiter::class),
        ));

        // REST controllers.
        $container->register(OAuthController::class, fn(ContainerInterface $c) => new OAuthController(
            $c->get(self::PROVIDER_REGISTRY),
            $c->get(StateStore::class),
            $c->get(SessionCookie::class),
            $c->get(MemberRepository::class),
            $c->get(CurrentSession::class),
            $c->get(SessionRevocationList::class),
            $c->get(SessionCsrf::class),
            $c->get(RateLimiter::class),
            $c->get(AuditLogger::class),
        ));

        $container->register(RateLimiter::class, fn() => new RateLimiter());
        $container->register(SendmailTransport::class, fn() => new SendmailTransport());
        $container->register(PasswordAuthController::class, fn(ContainerInterface $c) => new PasswordAuthController(
            $c->get(PasswordAuthenticator::class),
            $c->get(SessionCookie::class),
            $c->get(MemberRepository::class),
            $c->get(AuditLogger::class),
            $c->get(RateLimiter::class),
        ));

        $container->register(NearestMembersController::class, fn(ContainerInterface $c) => new NearestMembersController(
            $c->get(NearestMembersResolver::class),
            $c->get(AuditLogger::class),
            $c->get(CurrentSession::class),
            $c->get(CallAttemptRepository::class),
            $c->get(ResponsivenessScorer::class),
            $c->get(AttemptTokenMinter::class),
            $c->get(RateLimiter::class),
            $c->get(SessionCsrf::class),
            $c->get(TrainingMode::class),
        ));

        $container->register(CallAttemptController::class, fn(ContainerInterface $c) => new CallAttemptController(
            $c->get(CallAttemptRepository::class),
            $c->get(AttemptTokenMinter::class),
            $c->get(CurrentSession::class),
            $c->get(AuditLogger::class),
            $c->get(SessionCsrf::class),
            $c->get(TrainingMode::class),
        ));

        $container->register(CallRequestController::class, fn(ContainerInterface $c) => new CallRequestController(
            $c->get(CallRequestRepository::class),
            $c->get(CurrentSession::class),
            $c->get(CallRequestMailer::class),
            $c->get(SessionCsrf::class),
            $c->get(RateLimiter::class),
        ));

        // Telephone responders: the list, what panellists can do, and the
        // emails asking responders to accept the privacy policy.
        $container->register(PrivacyInvitationMailer::class, fn() => new PrivacyInvitationMailer());
        $container->register(PrivacyInvitations::class, fn(ContainerInterface $c) => new PrivacyInvitations(
            $c->get(MemberRepository::class),
            $c->get(MemberRevisor::class),
            $c->get(PrivacyPolicyRepository::class),
            $c->get(PrivacyInvitationMailer::class),
        ));
        $container->register(RespondersController::class, fn(ContainerInterface $c) => new RespondersController(
            $c->get(MemberRepository::class),
            $c->get(MemberFactory::class),
            $c->get(MemberRevisor::class),
            $c->get(PrivacyInvitations::class),
            $c->get(CurrentSession::class),
            $c->get(SessionCsrf::class),
            $c->get(RateLimiter::class),
            $c->get(AuditLogger::class),
            $c->get(TrainingMode::class),
        ));
        $container->register(
            PrivacyAcceptanceController::class,
            fn(ContainerInterface $c) => new PrivacyAcceptanceController(
                $c->get(PrivacyInvitations::class),
                $c->get(CurrentSession::class),
                $c->get(SessionCsrf::class),
                $c->get(RateLimiter::class),
                $c->get(AuditLogger::class),
            )
        );

        // Applying to be a telephone responder, or recommending one.
        $container->register(GroupChoices::class, fn(ContainerInterface $c) => new GroupChoices(
            $c->get(GroupRepository::class),
        ));
        $container->register(ApplicationController::class, fn(ContainerInterface $c) => new ApplicationController(
            $c->get(MemberRepository::class),
            $c->get(MemberFactory::class),
            $c->get(MemberRevisor::class),
            $c->get(GroupChoices::class),
            $c->get(CurrentSession::class),
            $c->get(SessionCsrf::class),
            $c->get(RateLimiter::class),
            $c->get(AuditLogger::class),
        ));

        // Frontend + admin.
        $container->register(PageRouter::class, fn(ContainerInterface $c) => new PageRouter(
            $c->get(CurrentSession::class),
            $c->get(SessionCsrf::class),
            $c->get(PrivacyInvitations::class),
            $c->get(GroupChoices::class),
        ));

        $container->register(SettingsPage::class, fn(ContainerInterface $c) => new SettingsPage(
            $c->get(Settings::class),
        ));

        $container->register(CallAttemptsPage::class, fn(ContainerInterface $c) => new CallAttemptsPage(
            $c->get(CallAttemptRepository::class),
            $c->get(MemberViewFactory::class),
            $c->get(MemberRepository::class),
        ));

        $container->register(CallRequestsPage::class, fn(ContainerInterface $c) => new CallRequestsPage(
            $c->get(CallRequestRepository::class),
            $c->get(AuditLogger::class),
            $c->get(MemberRepository::class),
        ));

        $container->register(MemberSearchPage::class, fn(ContainerInterface $c) => new MemberSearchPage(
            $c->get(NearestMembersResolver::class),
            $c->get(MemberViewFactory::class),
        ));
    }
}
