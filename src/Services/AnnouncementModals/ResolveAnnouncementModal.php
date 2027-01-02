<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AnnouncementModals;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ClaimAnnouncementModalImpression;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\AnnouncementModal;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which announcement modal - if any - the page being rendered opens by itself
 * (docs/features/announcement-modals.md). At most one per page view, at most once per player ever.
 *
 * A page view only *offers* a modal: decided from the request and the viewer's already loaded profile, so it costs no
 * query and uses nothing up. Once the page stayed in front of the player, the browser asks for the modal
 * (ClaimAnnouncementModalController) and claim() - the single write, once per player and modal in their lifetime -
 * decides which one request may open it. A page that was replaced before that (the apps load a page up to three times
 * while they start) took nothing.
 */
final class ResolveAnnouncementModal implements ResetInterface
{
    /** Nobody gets two different announcement modals within this many days */
    public const int COOLDOWN_DAYS = 14;

    /**
     * Pages in the middle of something: paying, signing in, timing a puzzle, filling a form, a reveal moment, running an
     * event (the organisers' tools - an offer over the participants sheet or the results desk on event
     * day is in the way). A modal skipped here is not lost - it waits for the next page that can take
     * the interruption.
     */
    public const array QUIET_ROUTES = [
        // The picture editor: somebody is in the middle of making something
        'result_picture', 'month_recap',
        'membership', 'buy_membership', 'billing_portal', 'stripe_checkout_success', 'claim_voucher',
        'free_trial_started',
        'login', 'logout', 'register', 'registration_welcome', 'getting_started', 'verify_email', 'confirm_email', 'correct_email_address',
        'sign_in_link_request', 'sign_in_link_check', 'set_password_after_sign_in_link', 'sign_in_changes',
        'request_password_reset', 'password_reset', 'account_set_password', 'change_account_password',
        'change_account_email', 'undo_email_change', 'request_account_deletion', 'confirm_account_deletion', 'account_deleted',
        'social_register_confirm', 'oauth2_authorize', 'oauth2_device_code', 'claim_oauth2_credentials',
        'edit_profile', 'edit_player_code', 'settings', 'settings_privacy', 'settings_features', 'push_notification_settings', 'notification_settings_topic', 'settings_security', 'settings_two_factor', 'two_factor_challenge',
        'settings_appearance', 'settings_developers', 'settings_connected_apps', 'settings_delete_account', 'puzzle_add', 'legacy_add_time', 'edit_time', 'delete_time', 'added_time_recap',
        'added_tracking_recap', 'xp_launch_reveal', 'badge_reveals',
        // A clock runs or is about to. Every page of a stopwatch and of puzzle chess has to stand here (AnnouncementModalTest)
        'puzzle_chess', 'puzzle_chess_copy', 'puzzle_chess_kept_games', 'puzzle_chess_kept_game', 'puzzle_chess_kept_game_puzzle', 'puzzle_chess_people', 'stopwatch', 'stopwatch_puzzle', 'finish_stopwatch', 'round_stopwatch', 'manage_round_stopwatch',
        'stopwatch_join', 'stopwatch_code', 'stopwatch_party', 'stopwatch_people', 'stopwatch_people_add', 'stopwatch_people_new',
        'participants_sheet', 'results_desk', 'round_seating', 'live_results', 'competition_results_overview',
        'competition_check_in', 'competition_name_tags', 'registrations_by_round', 'put_into_whole_team', 'choose_registration_rounds', 'my_registration',
        // Online competitions: the organiser's set-up (docs/features/online-competitions/)
        'online_round_settings', 'online_links',
        // Online competitions: the participant's page - a camera and a running clock
        'compete_page',
        // Online competitions: the organiser's control room, the review and its accuracy report
        'online_control_room', 'online_review', 'online_accuracy',
        // Online competitions: the host's studio and its Stage tab - on air
        'online_studio', 'online_stage',
        // Online competitions: the Broadcast's director page - on air
        'online_broadcast',
        // Online competitions: the public watch page - full-screen video, also an OBS browser source
        'online_watch', 'online_stage_watch',
        // "Watch the broadcast": the organiser's stream beside the live results
        'online_broadcast_watch',
    ];

    private bool $resolved = false;
    private null|AnnouncementModal $modal = null;

    /**
     * @param iterable<AnnouncementModalRule> $rules
     */
    public function __construct(
        #[AutowireIterator(AnnouncementModalRule::TAG)]
        readonly private iterable $rules,
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlatformDetector $platformDetector,
        readonly private MessageBusInterface $messageBus,
        readonly private ClockInterface $clock,
    ) {
    }

    public function forCurrentRequest(): null|AnnouncementModal
    {
        if ($this->resolved === false) {
            $this->resolved = true;
            $this->modal = $this->resolve();
        }

        return $this->modal;
    }

    /** Would this viewer still get exactly this modal? Asked again by the browser, long after the page was rendered. */
    public function isOffered(AnnouncementModal $modal): bool
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $viewer !== null && $this->firstModalFor($viewer) === $modal;
    }

    /** True for exactly one caller per player and modal, ever - only that one may open it */
    public function claim(AnnouncementModal $modal): bool
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return false;
        }

        $envelope = $this->messageBus->dispatch(new ClaimAnnouncementModalImpression($viewer->playerId, $modal));

        return $envelope->last(HandledStamp::class)?->getResult() === true;
    }

    public function reset(): void
    {
        $this->resolved = false;
        $this->modal = null;
    }

    private function resolve(): null|AnnouncementModal
    {
        $request = $this->requestStack->getMainRequest();

        // An error page is rendered in a sub-request of its own - it borrows the layout, not the moment
        if ($request === null || $request !== $this->requestStack->getCurrentRequest()) {
            return null;
        }

        if ($this->canBeInterrupted($request) === false) {
            return null;
        }

        // A page that an app's HTTP client fetched is shown to nobody
        if (PlatformDetector::isAppHttpClient($request)) {
            return null;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $viewer === null ? null : $this->firstModalFor($viewer);
    }

    private function firstModalFor(PlayerProfile $viewer): null|AnnouncementModal
    {
        $now = $this->clock->now();
        $inApp = $this->platformDetector->isWeb() === false;
        $cooldownStart = $now->modify('-' . self::COOLDOWN_DAYS . ' days');
        $inCooldown = false;

        foreach ($viewer->modalImpressions as $displayedAt) {
            if ($displayedAt > $cooldownStart) {
                $inCooldown = true;
            }
        }

        $rules = [];

        foreach ($this->rules as $rule) {
            $rules[$rule->modal()->value] = $rule;
        }

        // Enum order is the priority
        foreach (AnnouncementModal::cases() as $modal) {
            $rule = $rules[$modal->value] ?? null;

            if ($rule === null || isset($viewer->modalImpressions[$modal->value])) {
                continue;
            }

            // No offers in the native apps (docs/features/mobile-apps/README.md D5)
            if ($inApp && $modal->showsInApps() === false) {
                continue;
            }

            if ($inCooldown && $modal->ignoresCooldown() === false) {
                continue;
            }

            if ($rule->isEligible($viewer, $now)) {
                return $modal;
            }
        }

        return null;
    }

    /**
     * Only a full page a person navigated to: not a form answer, not a Turbo Frame or Live Component
     * fragment (the modal lives in the layout, a fragment has no place for it), not a
     * step of a flow that carries its way back in `?return=`.
     */
    private function canBeInterrupted(Request $request): bool
    {
        if ($request->isMethod(Request::METHOD_GET) === false) {
            return false;
        }

        if ($request->headers->has('Turbo-Frame') || $request->isXmlHttpRequest()) {
            return false;
        }

        // A page the browser loads ahead (Chrome while an address is typed): it may never be shown to anybody
        if (str_contains((string) $request->headers->get('Sec-Purpose', ''), 'prefetch')) {
            return false;
        }

        if ($request->query->has('return')) {
            return false;
        }

        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        if (!is_string($route) || $route === '' || str_starts_with($route, '_') || str_starts_with($route, 'ux_live_component')) {
            return false;
        }

        if (str_starts_with($route, 'admin') || str_contains($route, 'internal_api') || str_starts_with($route, 'api_')) {
            return false;
        }

        // The apps open these as a sheet or a full-screen story of their own: no window over a window
        if ($this->platformDetector->isWeb() === false && NativePathConfiguration::isModal($route, $this->platformDetector->detect())) {
            return false;
        }

        return in_array($route, self::QUIET_ROUTES, true) === false;
    }
}
