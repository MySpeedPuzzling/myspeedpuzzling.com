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
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use SpeedPuzzling\Web\Value\VenueAttempt;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The online venue's page (docs/features/online-competitions/venue.md §3) - the organisation's lasting address
 * (`/play/{slug}` → here, in the visitor's language). One phone-first screen whose state is, in this order:
 * 1. **waiting** - this browser holds the secret of a check-in waiting for a host (OnlineVenueCookie `msp_venue_wait`):
 *    "The organiser will let you in" (never why), live by Mercure with polling behind it (`online_venue_status`). A yes
 *    sends the browser to its personal link (a guest's browser keeps it - `msp_venue`); a no shows the form again with
 *    a neutral line. A player's check-in counts only while that player is signed in (a shared computer: whoever sits
 *    there next never gets their link). Who asked as a guest and signed in since gets the one-tap form instead - checking
 *    in with the account takes the guest's check-in back;
 * 2. **welcome back** - a guest whose browser keeps a personal link of one of the organisation's events (`msp_venue`):
 *    their name and "Open my competition page", also after the round; "Not you?" forgets it. Once that event is over and
 *    another one is open, the other one's form comes first and the earlier page is a small link; while both are on, a
 *    small link leads to the other one's form (`?event=`);
 * 3. **nothing now** - no event in the venue's window (GetVenueEvents): the next date, or nothing planned;
 * 4. **the form** - the event (a choice when several are open; a finished one comes last and is never picked for them),
 *    the passcode, then a name (guest) or one tap (signed in), "I'm playing instead of …" folded away. A POST checks the
 *    CSRF token, the name, Turnstile (guests), then the door with its limits (OnlineVenueAttempts): **a wrong passcode
 *    and a closed venue give the same 422 and the same words** (a guess never learns which). CheckInToVenue decides; in =
 *    303 to the compete page, a request = 303 back here (waiting).
 * A guest never sees a name of the list. Before the passcode the page names the organisation only while it is public.
 * Never cached or indexed, no Referer leaves it; the route names start with `online_venue` - OnlineTokenRedactor keeps
 * the cookies' secrets out of the logs. Full page, plain form post (`data-turbo="false"`, Turnstile's token is single use).
 */
final class OnlineVenueController extends AbstractController
{
    public const string TURNSTILE_ACTION = 'online_venue';
    public const string CSRF_TOKEN_ID = 'submit';
    // How long a host's yes sends the waiting browser to the personal link at least - before the event's first round has
    // started it does so however long ago it was given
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
        private readonly OnlineVenueAttempts $attempts,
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
        $response = $this->handle($request, $slug);

        // The cookie is a guest's only: one pointing at a row linked to an account since (they signed in on their
        // competition page) is never used, and goes
        if ($this->cookiePointsAtAPlayersRow($request) && OnlineVenueCookie::isSetOn($response) === false) {
            $this->cookie->forget($response, strtolower($slug));
        }

        return $response;
    }

    private function handle(Request $request, string $slug): Response
    {
        $venue = $this->venueRepository->findBySlug($slug);

        if ($venue === null) {
            return self::private($this->render('online_venue/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $pageUrl = $this->generateUrl('online_venue_page', ['slug' => $venue->slug]);

        if ($slug !== $venue->slug) {
            return self::private($this->redirect($pageUrl, Response::HTTP_MOVED_PERMANENTLY));
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        // A check-in of this browser waiting for a host - or just answered
        $waiting = $this->waitingCheckIn($request, $venue, $profile);

        if ($request->isMethod('POST') && $request->request->getString('action') === 'forget') {
            $this->withdraw($request, $waiting);
            $response = $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            $this->cookie->forget($response, $venue->slug);
            $this->cookie->forgetWait($response, $venue->slug);

            return self::private($response);
        }

        $notice = null;
        $answered = false;

        // 1. Waiting - unless they asked as a guest and signed in since: their account may let them in at once
        $askedAsGuest = $waiting !== null && $waiting->isPending() && $waiting->player === null && $profile !== null;

        if ($waiting !== null && $askedAsGuest === false) {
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

        $events = $this->getVenueEvents->ofOrganization($venue->organization->id->toString(), $this->clock->now());
        $askedFor = $request->query->getString('event');
        $guestAskedFor = $askedAsGuest ? self::eventOf($events['open'], $waiting->competition->id->toString()) : null;

        // 2. Coming back: a guest whose browser keeps their link - the event that is still to come goes first
        $known = $profile === null ? $this->knownGuest($request, $venue) : null;
        $knownEventId = $known?->competition->id->toString();
        $theirs = $knownEventId !== null ? self::eventOf($events['open'], $knownEventId) : null;
        $other = null;

        foreach ($known !== null ? $events['open'] : [] as $event) {
            if ($event->competitionId !== $knownEventId && $event->isFinished === false) {
                $other = $event;

                break;
            }
        }

        if ($known !== null && $request->isMethod('GET') && ($other === null || ($theirs !== null && $theirs->isFinished === false && self::eventOf($events['open'], $askedFor) === null))) {
            return self::private($this->withoutWait($this->render('online_venue/welcome_back.html.twig', [
                'venue' => $venue,
                'participant' => $known,
                'page_url' => $pageUrl,
                'other_event' => $other,
            ]), $venue, $answered));
        }

        // 3. Nothing to check in to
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

                    if ($askedAsGuest) {
                        $this->withdraw($request, $waiting);
                    }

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
            // null = they choose themselves: only finished ones are left, or the one they named is gone
            'chosen_event' => self::eventOf($events['open'], $values['event'])
                ?? self::eventOf($events['open'], $askedFor)
                ?? ($guestAskedFor?->isFinished === false ? $guestAskedFor : null)
                ?? $other
                ?? (count($events['open']) === 1 || $events['open'][0]->isFinished === false ? $events['open'][0] : null),
            // Their page of an earlier event stays a tap away
            'earlier' => $known,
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
     * The checks before anything is sent: the CSRF token, the name, Turnstile (guests only), the door. The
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

        return match ($this->attempts->attempt($venue, $values['passcode'], $request->getClientIp())) {
            VenueAttempt::Passed => [],
            VenueAttempt::Door => ['passcode' => 'online_venue.error.door'],
            VenueAttempt::TooMany => ['form' => 'online_venue.error.too_many'],
        };
    }

    /**
     * A check-in still waiting leaves the hosts' queue - a later yes would make a participant nobody holds
     */
    private function withdraw(Request $request, null|OnlineCheckInRequest $waiting): void
    {
        $waitToken = OnlineVenueCookie::readWait($request);

        if ($waiting === null || $waitToken === null || $waiting->isPending() === false) {
            return;
        }

        $competitionId = $waiting->competition->id->toString();
        $this->messageBus->dispatch(new WithdrawVenueCheckIn($competitionId, $waitToken));
        $this->liveUpdates->attendanceChanged($competitionId);
    }

    /**
     * The check-in this browser waits on (its secret cookie) - only one of this venue, and a player's only while that
     * same player is signed in. Otherwise it is left as it is: they sign in again and find it
     */
    private function waitingCheckIn(Request $request, OnlineVenue $venue, null|PlayerProfile $profile): null|OnlineCheckInRequest
    {
        $waitToken = OnlineVenueCookie::readWait($request);
        $checkIn = $waitToken !== null ? $this->requestRepository->findByWaitToken($waitToken) : null;

        if ($checkIn === null || $checkIn->venue->id->equals($venue->id) === false) {
            return null;
        }

        return $checkIn->player === null || $checkIn->player->id->toString() === $profile?->playerId ? $checkIn : null;
    }

    /**
     * A yes sends the waiting browser to the personal link until the event's first round starts - check-in opens hours
     * before, and people leave the page - and at least ANSWER_OPENS_MINUTES after it was given. Only while the row is
     * still the one the host let this person in as (a guest's row linked to no account, a player's row still theirs) -
     * the secret is no standing key: a later "New link" or an account link on the row closes it
     */
    private function answerStillOpens(OnlineCheckInRequest $waiting, CompetitionParticipant $participant): bool
    {
        if ($waiting->status !== VenueCheckInStatus::Accepted || $waiting->decidedAt === null || $participant->isDeleted() || $participant->onlineToken === null) {
            return false;
        }

        $now = $this->clock->now();

        if ($waiting->decidedAt < $now->modify('-' . self::ANSWER_OPENS_MINUTES . ' minutes')) {
            $event = $this->getVenueEvents->openOne($waiting->venue->organization->id->toString(), $waiting->competition->id->toString(), $now);

            if ($event === null || $event->hasBegun) {
                return false;
            }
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

    private function cookiePointsAtAPlayersRow(Request $request): bool
    {
        $token = OnlineVenueCookie::read($request);

        if ($token === null) {
            return false;
        }

        try {
            return $this->participantRepository->getByOnlineToken($token)->player !== null;
        } catch (OnlineLinkNotFound) {
            return false;
        }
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
     * The event a POST is about - the only one open needs no choice
     *
     * @param list<VenueEvent> $events
     */
    private static function chosenEvent(array $events, string $competitionId): null|VenueEvent
    {
        return count($events) === 1 && $competitionId === '' ? $events[0] : self::eventOf($events, $competitionId);
    }

    /**
     * @param list<VenueEvent> $events
     */
    private static function eventOf(array $events, string $competitionId): null|VenueEvent
    {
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
