<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\WithdrawVenueCheckIn;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Results\VenueEvent;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The online venue's page (docs/features/online-competitions/venue.md §3) - the organisation's lasting address
 * (`/play/{slug}` → here, in the visitor's language). One phone-first screen whose state is, in this order:
 * 1. **waiting** - this browser holds the secret of a check-in waiting for a host (OnlineVenueCookie `msp_venue_wait`):
 *    "The organiser will let you in" (never why), live by Mercure with polling behind it (`online_venue_status`). A yes
 *    sends the browser to its personal link (a guest's browser keeps it - `msp_venue`); a no shows the form again with
 *    a neutral line;
 * 2. **welcome back** - a guest whose browser keeps a personal link of one of the organisation's events (`msp_venue`):
 *    their name and "Open my competition page", also after the round; "Not you?" forgets it;
 * 3. **nothing now** - no event in the venue's window (GetVenueEvents): the next date, or nothing planned;
 * 4. **the form** - the event (a choice when several are open), the passcode, then a name (guest) or one tap (signed in),
 *    "I'm playing instead of …" folded away. A POST checks the CSRF token, the name, Turnstile (guests), the limits (per
 *    IP and per venue - every attempt counts), then the door: **a wrong passcode and a closed venue give the same 422
 *    and the same words** (a guess never learns which). CheckInToVenue decides; in = 303 to the compete page, a request =
 *    303 back here (waiting).
 * A guest never sees a name of the list. Before the passcode the page names the organisation only while it is public.
 * Never cached or indexed, no Referer leaves it; the route names start with `online_venue` - OnlineTokenRedactor keeps
 * the cookies' secrets out of the logs. Full page, plain form post (`data-turbo="false"`, Turnstile's token is single use).
 */
final class OnlineVenueController extends AbstractController
{
    public const string TURNSTILE_ACTION = 'online_venue';
    public const string CSRF_TOKEN_ID = 'submit';
    // How long a host's yes still sends the waiting browser to the personal link
    public const int ANSWER_OPENS_MINUTES = 60;

    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly OnlineCheckInRequestRepository $requestRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetVenueEvents $getVenueEvents,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineVenueCookie $cookie,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TurnstileVerifier $turnstile,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly RateLimiterFactoryInterface $onlineVenueIpLimiter,
        private readonly RateLimiterFactoryInterface $onlineVenueVenueLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/hrat/{slug}',
            'en' => '/en/play/{slug}',
            'es' => '/es/play/{slug}',
            'ja' => '/ja/play/{slug}',
            'fr' => '/fr/play/{slug}',
            'de' => '/de/play/{slug}',
        ],
        name: 'online_venue_page',
        requirements: ['slug' => OnlineVenueLinkController::SLUG_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $slug): Response
    {
        $venue = $this->venueRepository->findBySlug($slug);

        if ($venue === null) {
            return self::private($this->render('online_venue/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $pageUrl = $this->generateUrl('online_venue_page', ['slug' => $venue->slug]);

        if ($slug !== $venue->slug) {
            return self::private($this->redirect($pageUrl, Response::HTTP_MOVED_PERMANENTLY));
        }

        if ($request->isMethod('POST') && $request->request->getString('action') === 'forget') {
            // A check-in still waiting leaves the hosts' queue - a later yes would make a participant nobody holds
            $waiting = $this->waitingCheckIn($request, $venue);
            $waitToken = OnlineVenueCookie::readWait($request);

            if ($waiting !== null && $waitToken !== null && $waiting->isPending()) {
                $competitionId = $waiting->competition->id->toString();
                $this->messageBus->dispatch(new WithdrawVenueCheckIn($competitionId, $waitToken));
                $this->liveUpdates->attendanceChanged($competitionId);
            }

            $response = $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            $this->cookie->forget($response, $venue->slug);

            return self::private($response);
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $notice = null;
        $answered = false;

        // 1. A check-in of this browser waiting for a host - or just answered
        $waiting = $this->waitingCheckIn($request, $venue);

        if ($waiting !== null) {
            if ($waiting->isPending()) {
                return self::private($this->render('online_venue/waiting.html.twig', [
                    'venue' => $venue,
                    'page_url' => $pageUrl,
                    'status_url' => $this->generateUrl('online_venue_status', ['slug' => $venue->slug]),
                    'topic' => OnlineVenueLiveUpdates::checkInTopic($waiting->id->toString()),
                    'signed_in' => $profile !== null,
                ]));
            }

            $participant = $waiting->participant;

            $token = $participant?->onlineToken;

            if ($participant !== null && $token !== null && $this->answerStillOpens($waiting, $participant)) {
                $response = $this->redirectToRoute('compete_page', ['token' => $token], Response::HTTP_SEE_OTHER);
                $this->cookie->forgetWait($response, $venue->slug);

                if ($waiting->player === null && $participant->player === null) {
                    $this->cookie->remember($response, $venue->slug, $token);
                }

                return self::private($response);
            }

            // Answered - the secret is used up; only a no is said (a yes that no longer opens anything says nothing)
            $answered = true;
            $notice = $waiting->status === VenueCheckInStatus::Declined ? 'online_venue.notice.not_let_in' : null;
        }

        // 2. Coming back: a guest whose browser keeps their link
        $known = $profile === null ? $this->knownGuest($request, $venue) : null;

        if ($known !== null && $request->isMethod('GET')) {
            return self::private($this->withoutWait($this->render('online_venue/welcome_back.html.twig', [
                'venue' => $venue,
                'participant' => $known,
                'page_url' => $pageUrl,
            ]), $venue, $answered));
        }

        // 3. The events the venue checks people in to now
        $events = $this->getVenueEvents->ofOrganization($venue->organization->id->toString(), $this->clock->now());

        if ($events['open'] === []) {
            $response = self::private($this->render('online_venue/nothing_now.html.twig', [
                'venue' => $venue,
                'next' => $events['next'],
                'next_round' => $events['next'] !== null ? $this->competitionRoundRepository->get($events['next']->firstRoundId) : null,
            ], $request->isMethod('POST') ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));

            return $this->withoutWait($response, $venue, $answered);
        }

        $values = ['event' => '', 'name' => '', 'passcode' => '', 'instead_of' => ''];
        $errors = [];

        // 4. The form
        if ($request->isMethod('POST')) {
            $values = [
                'event' => $request->request->getString('event'),
                'name' => $request->request->getString('name'),
                'passcode' => $request->request->getString('passcode'),
                'instead_of' => $request->request->getString('instead_of'),
            ];
            $errors = $this->checkRequest($request, $venue, $profile, $values);
            $event = self::chosenEvent($events['open'], $values['event']);

            if ($errors === [] && $event === null) {
                $errors = ['event' => 'online_venue.error.event'];
            } elseif ($errors === []) {
                try {
                    $outcome = $this->checkIn($request, $venue, $event, $profile, $values);
                    $this->liveUpdates->attendanceChanged($event->competitionId);

                    return self::private($this->answer($venue, $outcome, $profile, $pageUrl));
                } catch (VenueCheckInRefused $refused) {
                    $errors = [self::fieldOf($refused->refusal) => 'online_venue.error.' . $refused->refusal->value];
                }
            }

            // The passcode is never sent back into the page
            $values['passcode'] = '';
        }

        $response = $this->render('online_venue/page.html.twig', [
            'venue' => $venue,
            'events' => $events['open'],
            'chosen_event' => self::chosenEvent($events['open'], $values['event'] !== '' ? $values['event'] : $request->query->getString('event')) ?? $events['open'][0],
            'profile' => $profile,
            'viewer_name' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : null,
            'values' => $values,
            'errors' => $errors,
            'notice' => $notice,
            'turnstile_site_key' => $profile === null && $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'page_url' => $pageUrl,
            'login_url' => $this->generateUrl('login', ['return' => $pageUrl]),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ]);

        if ($request->isMethod('POST')) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->withoutWait(self::private($response), $venue, $answered);
    }

    /**
     * @param array{event: string, name: string, passcode: string, instead_of: string} $values
     *
     * @throws VenueCheckInRefused
     */
    private function checkIn(Request $request, OnlineVenue $venue, VenueEvent $event, null|PlayerProfile $profile, array $values): VenueCheckInOutcome
    {
        try {
            $envelope = $this->messageBus->dispatch(new CheckInToVenue(
                checkInId: Uuid::uuid7()->toString(),
                venueId: $venue->id->toString(),
                competitionId: $event->competitionId,
                passcode: $values['passcode'],
                playerId: $profile?->playerId,
                typedName: $profile === null ? $values['name'] : null,
                insteadOfName: $values['instead_of'],
                waitToken: OnlineToken::generate(),
                locale: $request->getLocale(),
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            throw $previous instanceof VenueCheckInRefused ? $previous : $failed;
        }

        $outcome = $envelope->last(HandledStamp::class)?->getResult();
        assert($outcome instanceof VenueCheckInOutcome);

        return $outcome;
    }

    /**
     * In: the personal link (a guest's browser keeps it). Waiting: back here, the browser holding the check-in's secret.
     */
    private function answer(OnlineVenue $venue, VenueCheckInOutcome $outcome, null|PlayerProfile $profile, string $pageUrl): Response
    {
        if ($outcome->onlineToken !== null) {
            $response = $this->redirectToRoute('compete_page', ['token' => $outcome->onlineToken], Response::HTTP_SEE_OTHER);
            $this->cookie->forgetWait($response, $venue->slug);

            // Only a guest's own row: a signed-in player has their account, a shared computer must not keep their link
            if ($profile === null && $outcome->guestRow) {
                $this->cookie->remember($response, $venue->slug, $outcome->onlineToken);
            }

            return $response;
        }

        $response = $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);

        if ($outcome->waitToken !== null) {
            $this->cookie->rememberWait($response, $venue->slug, $outcome->waitToken);
        }

        return $response;
    }

    /**
     * The checks before anything is sent: the CSRF token, the name, Turnstile (guests only), the limits, the door. The
     * door's answer is one for a wrong passcode and a closed venue.
     *
     * @param array{event: string, name: string, passcode: string, instead_of: string} $values
     * @return array<string, string> field => translation key
     */
    private function checkRequest(Request $request, OnlineVenue $venue, null|PlayerProfile $profile, array $values): array
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return ['form' => 'online_venue.error.expired'];
        }

        if ($profile === null && trim($values['name']) === '') {
            return ['name' => 'online_venue.error.name_missing'];
        }

        if ($profile === null && $this->turnstile->isOn()) {
            $verdict = $this->turnstile->verify(
                $request->request->getString('cf-turnstile-response'),
                self::TURNSTILE_ACTION,
                $request->getHost(),
                $request->getClientIp(),
            );

            if ($verdict !== TurnstileVerdict::Passed) {
                return ['form' => $verdict === TurnstileVerdict::Unavailable ? 'online_venue.error.check_unavailable' : 'online_venue.error.check_failed'];
            }
        }

        foreach (
            [
            $this->onlineVenueIpLimiter->create($request->getClientIp() ?? 'unknown'),
            $this->onlineVenueVenueLimiter->create($venue->id->toString()),
            ] as $limiter
        ) {
            if ($limiter->consume()->isAccepted() === false) {
                return ['form' => 'online_venue.error.too_many'];
            }
        }

        if ($venue->isOpen === false || $venue->passcodeMatches($values['passcode']) === false) {
            return ['passcode' => 'online_venue.error.door'];
        }

        return [];
    }

    /**
     * The check-in this browser waits on (its secret cookie) - only one of this venue
     */
    private function waitingCheckIn(Request $request, OnlineVenue $venue): null|OnlineCheckInRequest
    {
        $waitToken = OnlineVenueCookie::readWait($request);
        $checkIn = $waitToken !== null ? $this->requestRepository->findByWaitToken($waitToken) : null;

        return $checkIn !== null && $checkIn->venue->id->equals($venue->id) ? $checkIn : null;
    }

    /**
     * A yes sends the waiting browser to the personal link only shortly after it was given, and only while the row is
     * still the one the host let this person in as (a guest's row linked to no account, a player's row still theirs) -
     * the secret is no standing key: a later "New link" or an account link on the row closes it
     */
    private function answerStillOpens(OnlineCheckInRequest $waiting, CompetitionParticipant $participant): bool
    {
        if ($waiting->status !== VenueCheckInStatus::Accepted || $waiting->decidedAt === null || $participant->isDeleted() || $participant->onlineToken === null) {
            return false;
        }

        if ($waiting->decidedAt < $this->clock->now()->modify('-' . self::ANSWER_OPENS_MINUTES . ' minutes')) {
            return false;
        }

        // A "New link" since the answer: that link is not the one the host handed over
        if ($participant->onlineTokenCreatedAt !== null && $participant->onlineTokenCreatedAt > $waiting->decidedAt) {
            return false;
        }

        return $waiting->player === null ? $participant->player === null : $participant->isConnectedTo($waiting->player);
    }

    /**
     * The guest whose personal link this browser keeps: a live row linked to no account, of one of the organisation's
     * events (its own or its series')
     */
    private function knownGuest(Request $request, OnlineVenue $venue): null|CompetitionParticipant
    {
        $token = OnlineVenueCookie::read($request);

        if ($token === null) {
            return null;
        }

        try {
            $participant = $this->participantRepository->getByOnlineToken($token);
        } catch (OnlineLinkNotFound) {
            return null;
        }

        $competition = $participant->competition;
        $organization = $competition->organization ?? $competition->series?->organization;

        if ($participant->isDeleted() || $participant->player !== null || $organization === null || $organization->id->equals($venue->organization->id) === false) {
            return null;
        }

        return $participant;
    }

    /**
     * An answered check-in's secret is used up once the page said so
     */
    private function withoutWait(Response $response, OnlineVenue $venue, bool $answered): Response
    {
        if ($answered) {
            $this->cookie->forgetWait($response, $venue->slug);
        }

        return $response;
    }

    /**
     * @param list<VenueEvent> $events
     */
    private static function chosenEvent(array $events, string $competitionId): null|VenueEvent
    {
        if (count($events) === 1 && $competitionId === '') {
            return $events[0];
        }

        foreach ($events as $event) {
            if ($event->competitionId === strtolower($competitionId)) {
                return $event;
            }
        }

        return null;
    }

    private static function fieldOf(VenueCheckInRefusal $refusal): string
    {
        return match ($refusal) {
            VenueCheckInRefusal::Door => 'passcode',
            VenueCheckInRefusal::NameMissing, VenueCheckInRefusal::NameTooLong => 'name',
            VenueCheckInRefusal::NotNow => 'event',
        };
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
