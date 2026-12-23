<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Exceptions\VenuePartnersAsked;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\WithdrawVenueCheckIn;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\VenueAccountOffer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Results\VenueDoorOfEvent;
use SpeedPuzzling\Web\Results\VenueEvent;
use SpeedPuzzling\Web\Results\VenueMatchChoice;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueReplacement;
use SpeedPuzzling\Web\Results\VenueTeamRound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Services\OnlineVenue\VenuePartnerStepPass;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueCheckInRepeat;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueAccountMatches;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use SpeedPuzzling\Web\Value\VenueAttempt;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueCheckInVia;
use SpeedPuzzling\Web\Value\VenueDoorCredentials;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorProof;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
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
 *    small link leads to the other one's form (`?event=`). A signed-in player checked in to an open event gets the same
 *    without a cookie and without the passcode (knownPlayer(): their account is the proof, as on the event's page);
 * 3. **nothing now** - no event in the venue's window (GetVenueEvents): the next date, or nothing planned. Only finished
 *    ones left in it: "This event is over" with the way to its results, no form;
 * 4. **the form** (venue.md "As built: A1, the venue door") - several events open and nothing says which: first "Which
 *    one are you here for?", a big button an event, the start nearest to now on top (byNearestStart()), nothing
 *    preselected; a finished one comes last and is never picked for them (theOnlyOneOn()). Then the chosen event's
 *    check-in: the passcode, then a name (guest) or one tap (signed in), one big button; another competition, "I'm
 *    playing instead of …", "Send your time" and the earlier page wait under one quiet "Other options". A POST checks the
 *    CSRF token, the name, Turnstile (guests), then the door with its limits (OnlineVenueAttempts): **a wrong passcode
 *    and a closed venue give the same 422 and the same words** (a guess never learns which). CheckInToVenue decides; in =
 *    303 to the compete page, a request = 303 back here (waiting). The form carries a random secret of its own (VenueCheckInRepeat::FORM_FIELD):
 *    a second request of the same form (a double tap) gets the outcome of the first (VenueCheckInRepeat) - without a
 *    second robot check, Turnstile's token being single use, but never without the passcode.
 * The partners for the event's pair and team rounds are asked in the same form, as its own step after the check-in
 * ("Who is your partner?", a question a round, venue-parts.md §9) with one big "I'll tell the organiser later" (`teams_later`
 * = every asked round later, laterInEveryRound()). The step is the server's answer to the check-in step's POST
 * (VenuePartnersAsked, nothing written): somebody the door lets in by their own place only for the pair/team rounds they
 * play in without a full pair or team - a Solo-only person goes straight in -, everybody else for every one of them. Its
 * POST (`partner_step`) is the whole check-in again with the partners, which are part of CheckInToVenue's decision; the
 * robot check and the door's count are spared once for exactly what was asked (VenuePartnerStepPass) - else checked in
 * full, the partner step carries the robot check's widget too. A refusal keeps the typed partners in the form. An
 * event of pairs and teams only wants an answer to at least one asked round. An unclear partner never keeps the
 * person out: their own page says the organiser will confirm. Such check-ins have limits of their own
 * (OnlineVenueAttempts::namesPartners()), by a cookie only a form with such a question sets.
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
    // A second request of the same form waits for the first (its robot check, its handler) - then it repeats its outcome
    /** Refusals about what the check-in step asks: that step is shown for them, also after the partner step */
    private const array CHECK_IN_STEP_FIELDS = ['name', 'passcode', 'event', 'match', 'instead_of'];
    private const int FORM_LOCK_SECONDS = 30;
    private const int FORM_LOCK_TRIES = 30;
    private const int FORM_LOCK_TRY_EVERY_MS = 150;

    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly OnlineCheckInRequestRepository $requestRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetVenueEvents $getVenueEvents,
        private readonly GetVenueReplacement $getVenueReplacement,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineVenueCookie $cookie,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TurnstileVerifier $turnstile,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly OnlineVenueAttempts $attempts,
        private readonly VenueCheckInRepeat $repeat,
        private readonly GetCompetitionParticipants $getCompetitionParticipants,
        private readonly LockFactory $lockFactory,
        private readonly OnlineJoinCoPuzzlers $coPuzzlers,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly PartnersOfEvent $partnersOfEvent,
        private readonly CompetitionRepository $competitionRepository,
        private readonly VenueDoor $door,
        private readonly VenueDoorKeys $doorKeys,
        private readonly VenueAccountMatches $accountMatches,
        private readonly VenuePartnerStepPass $partnerStepPass,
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

        // A QR code's door key in the address: into its cookie, and on to the address without it at once
        if ($request->isMethod('GET') && $request->query->has(VenueDoorKeys::QUERY_PARAMETER)) {
            return self::withoutKeyInAddress($request, $this->cookie, $venue->slug, $pageUrl);
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        // A check-in of this browser waiting for a host - or just answered
        $waiting = $this->waitingCheckIn($request, $venue, $profile);

        if ($request->isMethod('POST') && in_array('forget', [$request->request->getString('act'), $request->request->getString('action')], true)) {
            $this->withdraw($request, $waiting);
            $response = $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            $this->cookie->forget($response, $venue->slug);
            $this->cookie->forgetWait($response, $venue->slug);
            $this->cookie->forgetKnown($response, $venue->slug);
            $this->cookie->forgetKey($response, $venue->slug);

            return self::private($response);
        }

        $notice = null;
        $answered = false;

        // 1. Waiting - unless they asked as a guest and signed in since: their account may let them in at once
        $askedAsGuest = $waiting !== null && $waiting->isPending() && $waiting->player === null && $profile !== null;

        // A guest's request at a door that takes accounts only since they asked: no host can let them in any more (a yes
        // is refused, VenueAnswerRefusal::AccountRequired) - it ends, and the page says why, with the sign-in
        if ($waiting !== null && $askedAsGuest === false && $waiting->isPending() && $waiting->player === null && $venue->doorOf($waiting->competition)->takesGuests() === false) {
            $this->withdraw($request, $waiting);
            $answered = true;
            $notice = 'online_venue.notice.account_now';
            $waiting = null;
        }

        if ($waiting !== null && $askedAsGuest === false) {
            if ($waiting->isPending()) {
                // A form sent again from a browser that waits (another tab, Back, a resend) asks nothing new: it goes to
                // the waiting page by a GET - a POST never answers 200 (Turbo would drop it), and nothing is dispatched
                if ($request->isMethod('POST')) {
                    return self::private($this->redirect($pageUrl, Response::HTTP_SEE_OTHER));
                }

                return self::private($this->render('online_venue/waiting.html.twig', [
                    'venue' => $venue,
                    'page_url' => $pageUrl,
                    'status_url' => $this->generateUrl('online_venue_status', ['slug' => $venue->slug]),
                    'topic' => OnlineVenueLiveUpdates::checkInTopic($waiting->id->toString()),
                    'signed_in' => $profile !== null,
                    'typed_name' => $waiting->typedName,
                    'instead_of' => $waiting->insteadOfName,
                    'is_guest' => $waiting->player === null,
                    'partners' => $this->partnersOf($waiting),
                ]));
            }

            $participant = $waiting->participant;

            $token = $participant?->onlineToken;

            if ($participant !== null && $token !== null && $this->answerStillOpens($waiting, $participant)) {
                $response = $this->redirectToRoute('compete_page', ['token' => $token], Response::HTTP_SEE_OTHER);
                $this->cookie->forgetWait($response, $venue->slug);

                if ($waiting->player === null && $participant->player === null) {
                    $this->cookie->remember($response, $venue->slug, $token);
                    $this->rememberThisDevice($response, $venue, $venue->doorOf($waiting->competition), $waiting->id->toString());
                }

                return self::private($response);
            }

            // Answered - the secret is used up; a no is said, and so is a request that ended with no host's answer (another
            // browser's request of the name took its place after a while) - a yes that no longer opens anything says nothing
            $answered = true;
            $notice = match ($waiting->status) {
                VenueCheckInStatus::Declined => 'online_venue.notice.not_let_in',
                VenueCheckInStatus::Withdrawn => 'online_venue.notice.request_ended',
                default => null,
            };
        }

        $events = $this->getVenueEvents->ofOrganization($venue->organization->id->toString(), $this->clock->now());
        $askedFor = $request->query->getString('event');
        $guestAskedFor = $askedAsGuest ? self::eventOf($events['open'], $waiting->competition->id->toString()) : null;

        // 2. Coming back: a guest whose browser keeps their link, a player checked in with their account - the event that is
        // still to come goes first
        $known = $profile === null ? $this->knownGuest($request, $venue) : $this->knownPlayer($events['open'], $profile);
        $knownEventId = $known?->competition->id->toString();
        $theirs = $knownEventId !== null ? self::eventOf($events['open'], $knownEventId) : null;
        $other = null;

        foreach ($known !== null ? $events['open'] : [] as $event) {
            if ($event->competitionId !== $knownEventId && $event->isFinished === false) {
                $other = $event;

                break;
            }
        }

        // "I'm playing instead of someone" of a player who is in already
        $wantsTheForm = $profile !== null && $theirs !== null && $theirs->isFinished === false && $request->query->getBoolean('form');
        // "Another competition" (Other options): "Which one are you here for?" itself, whatever would be picked for them
        $wantsTheChoice = $request->isMethod('GET') && $request->query->getBoolean('choose') && count($events['open']) > 1;

        if ($known !== null && $wantsTheForm === false && $wantsTheChoice === false && $request->isMethod('GET') && ($other === null || ($theirs !== null && $theirs->isFinished === false && self::eventOf($events['open'], $askedFor) === null))) {
            return self::private($this->withoutWait($this->render('online_venue/welcome_back.html.twig', [
                'venue' => $venue,
                'participant' => $known,
                'page_url' => $pageUrl,
                'other_event' => $other,
                'is_guest' => $profile === null,
                'form_url' => $profile !== null && $theirs?->isFinished === false ? $pageUrl . '?event=' . $theirs->competitionId . '&form=1' : null,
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

        // Every one of them is over: nobody arrives any more, the results are what people come for
        if (self::areOver($events['open'])) {
            $response = self::private($this->render('online_venue/event_over.html.twig', [
                'venue' => $venue,
                'finished' => array_map(fn (VenueEvent $event): array => [
                    'name' => $event->name,
                    'url' => $this->eventUrl($event),
                ], array_reverse($events['open'])),
                'next' => $events['next'],
                'next_round' => $events['next'] !== null ? $this->competitionRoundRepository->get($events['next']->firstRoundId) : null,
            ], $request->isMethod('POST') ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));

            return $this->withoutWait($response, $venue, $answered);
        }

        $doors = $this->doorsOf($request, $venue, $events['open'], $profile);
        $hosted = array_values(array_filter($events['open'], static fn (VenueEvent $event): bool => $doors[$event->competitionId]->isHost() && $event->isFinished === false));

        // A host never stands at the door: their way is to the event's pages - and, asked for, the form without a passcode
        if ($hosted !== [] && $request->isMethod('GET') && $request->query->getBoolean('form') === false) {
            return self::private($this->withoutWait($this->render('online_venue/host.html.twig', [
                'venue' => $venue,
                'hosted' => $hosted,
                'page_url' => $pageUrl,
            ]), $venue, $answered));
        }

        $values = ['event' => '', 'name' => '', 'passcode' => '', 'instead_of' => ''];
        $errors = [];
        [$replacedAt, $replaced] = $profile !== null ? $this->replacedAt($events['open'], $profile) : [null, null];
        $formKey = self::formKeyOf($request);
        $typedTeams = self::typedTeams($request);
        $keyRefused = false;
        // "Who is your partner?" - the rounds the server asks about now (the partner step is its answer to a check-in)
        $partnerRounds = [];
        // ... a pass for its answer was just left (VenuePartnerStepPass): its buttons need not wait for a new robot check
        $partnerPassHeld = false;
        // ... a refusal about the check-in step's own fields: that step first, the partners along out of sight
        $checkInStepFirst = false;

        // 4. The form
        if ($request->isMethod('POST')) {
            $values = [
                'event' => $request->request->getString('event'),
                'name' => $request->request->getString('name'),
                'passcode' => $request->request->getString('passcode'),
                'instead_of' => $request->request->getString('instead_of'),
            ];
            $event = self::chosenEvent($events['open'], $values['event']);
            // The partner step was shown and sends its answers (its own field) - or a page from before the server asked
            // sends its partner fields anyway: then they are the answer, as they always were. After Back (`partners_back`)
            // they come along only to be filled in again when the server asks anew for whom it is now
            $partnersAnswered = $request->request->has('partner_step') || $request->request->getString('teams_later') === '1'
                || ($request->request->has('teams') && $request->request->has('partners_back') === false);

            // "I'll tell the organiser later" (the partner step's own button): no partner now, for every round it asked about
            if ($event !== null && $request->request->getString('teams_later') === '1') {
                $typedTeams = self::laterInEveryRound($event, $typedTeams);
            }

            $teams = $event !== null && $partnersAnswered ? self::teamsOf($typedTeams, $event) : [];
            $outcome = null;
            // Nothing waits for a request another site sent
            $lock = $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) ? $this->lockOfForm($profile, $formKey) : null;

            try {
                // This very form passed the robot check and the door a moment ago for exactly this: the partner step's answer
                // spares both once (VenuePartnerStepPass, taken under the form's lock - a second tap at once finds it gone)
                $takePass = fn (): bool => $event !== null
                    && $this->partnerStepPass->take($formKey, $venue->id->toString(), $event->competitionId, $profile?->playerId, $values['name'], $values['instead_of'])
                    && $partnersAnswered;
                $repeats = $event !== null && $this->repeatsACheckIn($formKey, $venue, $event, $profile, $values, $teams);
                $errors = $this->checkRequest($request, $venue, $event, $profile, $values, $teams, $repeats, $partnersAnswered ? self::firstUnanswered($typedTeams, $event, $teams) : null, $takePass);

                if ($errors === [] && $event === null) {
                    $errors = ['event' => 'online_venue.error.event'];
                } elseif ($errors === []) {
                    $askPartnersIn = $partnersAnswered ? [] : array_map(static fn (VenueTeamRound $round): string => $round->id, $event->teamRounds);
                    $outcome = $this->checkIn($request, $venue, $event, $profile, $values, $teams, $formKey, $repeats, $askPartnersIn);
                }
            } catch (VenueCheckInRefused $refused) {
                $errors = [self::fieldOf($refused) => 'online_venue.error.' . $refused->refusal->value];
            } catch (VenuePartnersAsked $asked) {
                // In by the door - but first "Who is your partner?" for these rounds; the next POST of this form is the check-in
                $partnerRounds = array_values(array_filter($event->teamRounds, static fn (VenueTeamRound $round): bool => in_array($round->id, $asked->roundIds, true)));
                $this->partnerStepPass->remember($formKey, $venue->id->toString(), $event->competitionId, $profile?->playerId, $values['name'], $values['instead_of']);
                $partnerPassHeld = true;
            } finally {
                $lock?->release();
            }

            // The QR code's key brought no passcode and the door stayed shut because the key is old: say so, forget it,
            // the passcode field from now on. Only at an open venue: while it is closed every key - the current one or an
            // old one - gets the door's own words byte for byte and keeps its cookie. (The page around it still shows the
            // passcode field only to who has no current key, as on any GET - a 22-character random key is not guessed.)
            $key = OnlineVenueCookie::readKey($request);
            if ($venue->isOpen && ($errors['passcode'] ?? null) === 'online_venue.error.door' && $key !== null && trim($values['passcode']) === '' && $this->doorKeys->matches($venue, $key) === false) {
                $errors['passcode'] = 'online_venue.error.door_key';
                $keyRefused = true;
            }

            if ($outcome !== null && $event !== null) {
                $this->liveUpdates->attendanceChanged($event->competitionId);

                if ($teams !== []) {
                    $this->partnersOfEvent->forget($event->competitionId);
                }

                if ($repeats === false && self::nameSomebody($teams)) {
                    $this->attempts->partnersCame($request->getClientIp(), 1 + $outcome->newPartners);
                }

                // The partners' links lead to the pair/team now: their open pages find out at the next beat
                foreach ($outcome->changedTokens as $token) {
                    $this->onlineAccessLight->forget($token);
                }

                if ($askedAsGuest) {
                    $this->withdraw($request, $waiting);
                }

                return self::private($this->answer($venue, $doors[$event->competitionId]->policy, $outcome, $profile, $pageUrl));
            }

            // A passcode the door refused is never sent back into the page; one it did not refuse stays in its field (the
            // guest's own typing - a lost robot check or a partner's name must not make them type it again; never in a URL)
            if (isset($errors['passcode'])) {
                $values['passcode'] = '';
            }

            // The partner step answered and something said no: what they typed for the partners stays in the form, with the
            // rounds it asked about - shown again, unless what needs a change is on the check-in step (the name, the
            // passcode…): then that step comes first and the partners go along out of sight
            if ($event !== null && $errors !== [] && ($partnersAnswered || array_any(array_keys($errors), static fn (string $field): bool => str_starts_with($field, 'team_')))) {
                $partnerRounds = array_values(array_filter($event->teamRounds, static fn (VenueTeamRound $round): bool => isset($typedTeams[$round->id])));
                $checkInStepFirst = array_intersect(array_keys($errors), self::CHECK_IN_STEP_FIELDS) !== [];
            }
        }

        if ($keyRefused) {
            $doors = $this->doorsOf($request, $venue, $events['open'], $profile, withKey: false);
        }

        $chosenEvent = $wantsTheChoice ? null : (self::eventOf($events['open'], $values['event'])
            ?? self::eventOf($events['open'], $askedFor)
            ?? ($guestAskedFor?->isFinished === false ? $guestAskedFor : null)
            ?? $other
            // Nothing says which: straight in only where there is nothing to choose - otherwise "Which one are you here for?"
            ?? self::theOnlyOneOn($events['open']));
        $chosenDoor = $chosenEvent !== null ? $doors[$chosenEvent->competitionId] : null;

        // A remembered device greets with the name of its earlier place - a name they may still change
        if ($profile === null && $request->isMethod('GET') && $chosenDoor?->rememberedName() !== null) {
            $values['name'] = (string) $chosenDoor->rememberedName();
        }

        $response = $this->render('online_venue/page.html.twig', [
            'venue' => $venue,
            'events' => $events['open'],
            // "Which one are you here for?": the nearest start on top, finished ones last
            'choices' => self::byNearestStart($events['open'], $this->clock->now()),
            // A host who takes part (?form=1) keeps it on the way to the form
            'choice_query' => $request->query->getBoolean('form') ? '&form=1' : '',
            // null = they choose themselves: several are open and nothing says which, or the one they named is gone
            'chosen_event' => $chosenEvent,
            'doors' => $doors,
            'chosen_door' => $chosenDoor,
            // One solid button for a guest (Jan, 2026-12-22): "Sign in with MySpeedPuzzling", the guest's form behind an
            // outline "Check in as a guest". Open as before after an answer (an error, a notice), with ?form=1 (the
            // button's own link without the script) and for whom the door knows already (a remembered device, the QR code)
            'guest_form_folded' => $profile === null
                && $chosenDoor !== null
                && $chosenDoor->takesGuests()
                && $errors === []
                && $partnerRounds === []
                && $notice === null
                && $request->query->getBoolean('form') === false
                && $chosenDoor->assessment->proof === VenueDoorProof::None
                && $chosenDoor->rememberedName() === null,
            // The events whose door asks this visitor for the passcode (the page shows the field for those only)
            'passcode_events' => array_keys(array_filter($doors, static fn (VenueDoorOfEvent $door): bool => $door->asksPasscode())),
            // A guest form at all: only where some open event takes guests
            'guests_welcome' => array_any($doors, static fn (VenueDoorOfEvent $door): bool => $door->takesGuests()),
            // Their page of an earlier event stays a tap away
            'earlier' => $known,
            'profile' => $profile,
            'viewer_name' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : null,
            'values' => $values,
            'errors' => $errors,
            'notice' => $notice,
            'replaced' => $replaced,
            'replaced_at' => $replacedAt,
            // On the partner step too: its answer is spared the check once (VenuePartnerStepPass), never stuck without one
            'turnstile_site_key' => $profile === null && $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'page_url' => $pageUrl,
            // Back to the same event after signing in, not to the choice - and to the form, when that is where they were
            'login_url' => $this->generateUrl('login', ['return' => self::returnAfterSignIn($pageUrl, count($events['open']) > 1 ? $chosenEvent : null, $request->query->getBoolean('form'))]),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'form_key' => $formKey,
            'teams' => $typedTeams,
            // "Who is your partner?" - only after the check-in step, only for these rounds (VenuePartnersAsked)
            'partner_rounds' => $partnerRounds,
            'partner_pass_held' => $partnerPassHeld,
            'check_in_step_first' => $checkInStepFirst,
            // The answer to "Is this you?" goes along with the partner step
            'match' => $partnerRounds !== [] ? self::matchOf($request) : null,
            // "Is this you?" (venue.md §3 "As built: signed-in people not on the list"): the free names of the list like
            // their own profile name, each named by its token - asked, nothing decided yet
            'match_choices' => isset($errors['match']) && $profile !== null && $chosenEvent !== null
                ? self::matchChoices($this->accountMatches->of($chosenEvent->competitionId, $profile->playerId, $profile->playerName))
                : [],
            // "I'll tell the organiser later" goes along with the answer to "Is this you?"
            'teams_later' => $request->request->getString('teams_later') === '1',
            // Only where there is somebody to pick for
            'co_puzzlers' => $profile !== null && array_any($events['open'], static fn (VenueEvent $event): bool => $event->teamRounds !== [])
                ? $this->coPuzzlers->offeredTo($profile->playerId)
                : [],
        ]);

        if ($request->isMethod('POST')) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($keyRefused) {
            $this->cookie->forgetKey($response, $venue->slug);
        }

        if ($profile === null && $this->cookie->deviceKey($request) === null && array_any($events['open'], static fn (VenueEvent $event): bool => $event->teamRounds !== [])) {
            $this->cookie->rememberDevice($response, $venue->slug);
        }

        return $this->withoutWait(self::private($response), $venue, $answered);
    }

    /**
     * @param array{event: string, name: string, passcode: string, instead_of: string} $values
     * @param list<VenueTeam> $teams
     * @param list<string> $askPartnersIn the pair and team rounds not asked about yet (CheckInToVenue::$askPartnersIn)
     *
     * @throws VenueCheckInRefused
     * @throws VenuePartnersAsked
     */
    private function checkIn(Request $request, OnlineVenue $venue, VenueEvent $event, null|PlayerProfile $profile, array $values, array $teams, string $formKey, bool $repeats, array $askPartnersIn): VenueCheckInOutcome
    {
        $door = $this->credentialsOf($request, $venue, $profile, $event->competitionId, $values['passcode']);

        try {
            $envelope = $this->messageBus->dispatch(new CheckInToVenue(
                checkInId: Uuid::uuid7()->toString(),
                venueId: $venue->id->toString(),
                competitionId: $event->competitionId,
                passcode: $values['passcode'],
                playerId: $profile?->playerId,
                typedName: $profile === null ? $values['name'] : null,
                insteadOfName: $values['instead_of'],
                waitToken: $formKey,
                locale: $request->getLocale(),
                repeatOnly: $repeats,
                teams: $teams,
                newPeopleLeft: self::nameSomebody($teams) ? $this->attempts->roomForNewPeople($request->getClientIp()) : 0,
                doorKey: $door->doorKey,
                host: $door->host,
                rememberedCheckInId: $door->rememberedCheckInId,
                rememberedSince: $door->rememberedSince,
                clientIp: $request->getClientIp(),
                deviceWaitToken: OnlineVenueCookie::readWait($request),
                match: $profile !== null ? self::matchOf($request) : null,
                askPartnersIn: $askPartnersIn,
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            throw $previous instanceof VenueCheckInRefused || $previous instanceof VenuePartnersAsked ? $previous : $failed;
        }

        $outcome = $envelope->last(HandledStamp::class)?->getResult();
        assert($outcome instanceof VenueCheckInOutcome);

        return $outcome;
    }

    /**
     * In: the personal link (a guest's browser keeps it). Waiting: back here, the browser holding the check-in's secret.
     */
    private function answer(OnlineVenue $venue, VenueDoorPolicy $door, VenueCheckInOutcome $outcome, null|PlayerProfile $profile, string $pageUrl): Response
    {
        if ($outcome->onlineToken !== null) {
            $response = $this->redirectToRoute('compete_page', ['token' => $outcome->onlineToken], Response::HTTP_SEE_OTHER);
            $this->cookie->forgetWait($response, $venue->slug);
            // Used: the key stays nowhere longer than it is needed
            $this->cookie->forgetKey($response, $venue->slug);

            // Only a guest's own row: a signed-in player has their account, a shared computer must not keep their link
            if ($profile === null && $outcome->guestRow) {
                $this->cookie->remember($response, $venue->slug, $outcome->onlineToken);
                $this->rememberThisDevice($response, $venue, $door, $outcome->checkInId);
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
     * "Remember this device" (VenueDoorPolicy::$rememberDays): a guest's browser that was let in keeps the signed check-in
     * for the venue's door - only while the event's door remembers devices, and only a check-in that proved something at
     * the door (VenueCheckInVia::remembersBy() - never one an open door let in; VenueDoor would not honour it either)
     */
    private function rememberThisDevice(Response $response, OnlineVenue $venue, VenueDoorPolicy $door, string $checkInId): void
    {
        if ($door->remembers() && $door->takesGuests() && VenueCheckInVia::remembersBy($this->requestRepository->find($checkInId)?->via)) {
            $this->cookie->rememberKnown($response, $venue->slug, $venue->id->toString(), $checkInId, $this->clock->now()->getTimestamp());
        }
    }

    /**
     * The checks before anything is sent: the CSRF token, the name, Turnstile (guests only), the door (VenueDoor: the
     * passcode only where the event's door asks this person for it - a QR code's wrong key is no passcode). The
     * door's answer is one for a wrong passcode and a closed venue. The second request of a check-in made a moment ago
     * ($repeats) brings the robot check's used token again: the first one passed it, and all this one gets is that outcome.
     *
     * @param array{event: string, name: string, passcode: string, instead_of: string} $values
     * @param list<VenueTeam> $teams
     * @param null|string $unanswered the round whose partner question needs an answer (firstUnanswered())
     * @param \Closure(): bool $takePass this very form passed the robot check and the door for exactly this a moment ago, and
     *     asked about the partners then (VenuePartnerStepPass, taken once the cheap checks passed) - the handler checks the
     *     passcode again
     * @return array<string, string> field => translation key
     */
    private function checkRequest(Request $request, OnlineVenue $venue, null|VenueEvent $event, null|PlayerProfile $profile, array $values, array $teams, bool $repeats, null|string $unanswered, \Closure $takePass): array
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return ['form' => 'online_venue.error.expired'];
        }

        if ($profile === null && trim($values['name']) === '') {
            return ['name' => 'online_venue.error.name_missing'];
        }

        if ($unanswered !== null) {
            return [self::teamField($unanswered, 0) => 'online_venue.error.partner_missing'];
        }

        $passed = $takePass();

        if ($profile === null && $repeats === false && $passed === false && $this->turnstile->isOn()) {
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

        // No event picked at a door that asks nobody the passcode: nothing was typed to be wrong - pick an event, nothing
        // counted among the wrong tries
        if ($event === null && $venue->door()->passcode === VenueDoorPasscode::Nobody) {
            return ['event' => 'online_venue.error.event'];
        }

        $attempt = $passed ? VenueAttempt::Passed : ($event === null
            ? $this->attempts->attempt($venue, $values['passcode'], $request->getClientIp())
            : $this->attempts->attemptDoor($venue, $this->doorOpensFor($request, $venue, $event, $profile, $values['passcode']), $request->getClientIp()));

        // A second request of one form does nothing new, and "I don't know yet" names nobody
        if ($attempt === VenueAttempt::Passed && $repeats === false && self::nameSomebody($teams)) {
            $attempt = $this->attempts->namesPartners($profile?->playerId, $this->cookie->deviceKey($request), $request->getClientIp()) ? VenueAttempt::Passed : VenueAttempt::TooMany;
        }

        return match ($attempt) {
            VenueAttempt::Passed => [],
            VenueAttempt::Door => ['passcode' => 'online_venue.error.door'],
            VenueAttempt::TooMany => ['form' => 'online_venue.error.too_many'],
        };
    }

    /**
     * What the visitor brought opens the event's door - its being open aside (OnlineVenueAttempts::attemptDoor() says that)
     */
    private function doorOpensFor(Request $request, OnlineVenue $venue, VenueEvent $event, null|PlayerProfile $profile, string $passcode): bool
    {
        $policy = $venue->doorOf($this->competitionRepository->get($event->competitionId));
        $credentials = $this->credentialsOf($request, $venue, $profile, $event->competitionId, $passcode);
        $assessment = $this->door->assess($venue, $policy, $event->competitionId, $credentials, $this->clock->now());

        return $assessment->asksPasscode === false || $venue->passcodeMatches($passcode);
    }

    /**
     * Whether this very form, with this very name, made a check-in a moment ago (VenueCheckInRepeat) - asked before the
     * robot check, answered by the handler only after the passcode was checked again
     *
     * @param array{event: string, name: string, passcode: string, instead_of: string} $values
     * @param list<VenueTeam> $teams
     */
    private function repeatsACheckIn(string $formKey, OnlineVenue $venue, VenueEvent $event, null|PlayerProfile $profile, array $values, array $teams): bool
    {
        return $this->repeat->outcomeOf(
            $formKey,
            $venue->id->toString(),
            $event->competitionId,
            $profile?->playerId,
            $values['name'],
            $values['instead_of'],
            $this->clock->now(),
            $teams,
        ) !== null;
    }

    /**
     * Two requests of one form at the same moment, one after the other: only then the second finds what the first one did.
     * Only where the robot check would refuse it (guests) - the handler serialises the rest. Null = not taken: the first
     * one takes unusually long, and this one goes the usual way
     */
    private function lockOfForm(null|PlayerProfile $profile, string $formKey): null|LockInterface
    {
        if ($profile !== null || $this->turnstile->isOn() === false) {
            return null;
        }

        $lock = $this->lockFactory->createLock('online_venue_form.' . hash('sha256', $formKey), self::FORM_LOCK_SECONDS);

        for ($try = 1; $lock->acquire() === false; $try++) {
            if ($try >= self::FORM_LOCK_TRIES) {
                return null;
            }

            usleep(self::FORM_LOCK_TRY_EVERY_MS * 1000);
        }

        return $lock;
    }

    /**
     * The form's secret as it was sent - the page shown again after an error keeps it; a new one for a new page
     */
    private static function formKeyOf(Request $request): string
    {
        $sent = $request->isMethod('POST') ? $request->request->getString(VenueCheckInRepeat::FORM_FIELD) : '';

        return OnlineToken::looksValid($sent) ? $sent : OnlineToken::generate();
    }

    /**
     * @param list<VenueEvent> $events
     */
    private static function areOver(array $events): bool
    {
        foreach ($events as $event) {
            if ($event->isFinished === false) {
                return false;
            }
        }

        return $events !== [];
    }

    /**
     * The event's own page - its results are there
     */
    private function eventUrl(VenueEvent $event): null|string
    {
        if ($event->slug === null) {
            return null;
        }

        if ($event->isEdition) {
            return $event->seriesSlug === null ? null : $this->generateUrl('edition_detail', ['seriesSlug' => $event->seriesSlug, 'editionSlug' => $event->slug]);
        }

        return $this->generateUrl('event_detail', ['slug' => $event->slug]);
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

        // A door for accounts only has no guest paths, this one neither
        return $venue->doorOf($competition)->takesGuests() ? $participant : null;
    }

    /**
     * The signed-in player's own place at one of the open events, once they are checked in: going, the link to their
     * account proven (CompetitionParticipant::isProvenToBeThePlayers() - a name they only picked is nobody's proof), not
     * taken back by a host, and with a round left (replacedAt()). The events come with the ones still to come first.
     *
     * @param list<VenueEvent> $events
     */
    private function knownPlayer(array $events, PlayerProfile $profile): null|CompetitionParticipant
    {
        foreach ($events as $event) {
            foreach ($this->getCompetitionParticipants->getPlayerConnections($event->competitionId, $profile->playerId) as $participantId) {
                $participant = $this->participantRepository->get($participantId);

                if (
                    $participant->isGoing()
                    && $participant->checkedInAt !== null
                    && $participant->onlineToken !== null
                    && $participant->isProvenToBeThePlayers()
                    && $this->requestRepository->wasLastTakenBack($participantId) === false
                    && $this->getVenueReplacement->isReplaced($participantId) === false
                ) {
                    return $participant;
                }
            }
        }

        return null;
    }

    /**
     * The open event where the signed-in player gave every round to somebody else ("I'm playing instead of …"): the page
     * says who plays for them, and the form lets them ask the host all the same. Only a row that is provably theirs.
     *
     * @param list<VenueEvent> $events
     * @return array{VenueEvent, VenueReplacement}|array{null, null}
     */
    private function replacedAt(array $events, PlayerProfile $profile): array
    {
        foreach ($events as $event) {
            foreach ($event->isFinished ? [] : $this->getCompetitionParticipants->getPlayerConnections($event->competitionId, $profile->playerId) as $participantId) {
                $participant = $this->participantRepository->get($participantId);
                $replacement = $participant->isGoing() && $participant->isProvenToBeThePlayers() ? $this->getVenueReplacement->of($participantId) : null;

                if ($replacement !== null) {
                    return [$event, $replacement];
                }
            }
        }

        return [null, null];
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

    /**
     * Where signing in leads back to: the chosen event when there is a choice, and the form (?form=1 - a host who takes
     * part) when that is where they were
     */
    private static function returnAfterSignIn(string $pageUrl, null|VenueEvent $event, bool $form): string
    {
        $query = array_filter([
            'event' => $event?->competitionId,
            'form' => $form ? '1' : null,
        ], static fn (null|string $value): bool => $value !== null);

        return $query === [] ? $pageUrl : $pageUrl . '?' . http_build_query($query);
    }

    /**
     * The event to show the form of when nothing says which (venue.md "As built: A1"): the only one, or the only one not
     * over yet - a finished one is there to look back at. Several on = null: the page asks "Which one are you here for?"
     *
     * @param list<VenueEvent> $events
     */
    private static function theOnlyOneOn(array $events): null|VenueEvent
    {
        if (count($events) === 1) {
            return $events[0];
        }

        $on = array_values(array_filter($events, static fn (VenueEvent $event): bool => $event->isFinished === false));

        return count($on) === 1 ? $on[0] : null;
    }

    /**
     * "Which one are you here for?": the start nearest to now first (one under way before one in three hours, one in ten
     * minutes before one that began two hours ago), finished ones last as they came
     *
     * @param list<VenueEvent> $events
     * @return list<VenueEvent>
     */
    private static function byNearestStart(array $events, DateTimeImmutable $now): array
    {
        $distance = static fn (VenueEvent $event): int => abs($event->firstStartsAt->getTimestamp() - $now->getTimestamp());
        $on = array_values(array_filter($events, static fn (VenueEvent $event): bool => $event->isFinished === false));
        usort($on, static fn (VenueEvent $a, VenueEvent $b): int => [$distance($a), $a->competitionId] <=> [$distance($b), $b->competitionId]);

        return [...$on, ...array_values(array_filter($events, static fn (VenueEvent $event): bool => $event->isFinished))];
    }

    /**
     * "I'll tell the organiser later": every pair and team round the partner step asked about answered with "later",
     * nothing typed
     *
     * @param array<string, array{members: list<array{name: string, pick: string}>, name: string, later: bool}> $typedTeams
     * @return array<string, array{members: list<array{name: string, pick: string}>, name: string, later: bool}>
     */
    private static function laterInEveryRound(VenueEvent $event, array $typedTeams): array
    {
        $typed = [];
        // The rounds the partner step asked about (its fields came along); a request without any - every round
        $asked = array_filter($event->teamRounds, static fn (VenueTeamRound $round): bool => isset($typedTeams[$round->id]));

        foreach ($asked !== [] ? $asked : $event->teamRounds as $round) {
            $typed[$round->id] = ['members' => [], 'name' => '', 'later' => true];
        }

        return $typed;
    }

    /**
     * The partners as they were sent, for every round in the form - what the page shows again after an error
     *
     * @return array<string, array{members: list<array{name: string, pick: string}>, name: string, later: bool}> round id => fields
     */
    private static function typedTeams(Request $request): array
    {
        $typed = [];

        foreach ($request->isMethod('POST') ? $request->request->all('teams') : [] as $roundId => $fields) {
            if (is_array($fields) === false) {
                continue;
            }

            $members = [];

            foreach (array_slice(is_array($fields['members'] ?? null) ? array_values($fields['members']) : [], 0, OnlineJoinPartnerSlots::MAX) as $member) {
                $members[] = [
                    'name' => is_array($member) && is_string($member['name'] ?? null) ? $member['name'] : '',
                    'pick' => is_array($member) && is_string($member['pick'] ?? null) ? $member['pick'] : '',
                ];
            }

            $typed[strtolower((string) $roundId)] = [
                'members' => $members,
                'name' => is_string($fields['name'] ?? null) ? $fields['name'] : '',
                'later' => ($fields['later'] ?? null) === '1',
            ];
        }

        return $typed;
    }

    /**
     * What they said about the chosen event's rounds
     *
     * @param array<string, array{members: list<array{name: string, pick: string}>, name: string, later: bool}> $typedTeams
     *
     * @return list<VenueTeam>
     */
    private static function teamsOf(array $typedTeams, VenueEvent $event): array
    {
        $teams = [];

        foreach ($typedTeams as $roundId => $typed) {
            $round = $event->teamRound($roundId);

            if ($round === null) {
                continue;
            }

            $teams[] = new VenueTeam(
                $round->id,
                array_map(
                    static fn (array $member): OnlineJoinMember => new OnlineJoinMember($member['name'], $member['pick'] !== '' ? $member['pick'] : null),
                    array_slice($typed['members'], 0, $round->slots()->count),
                ),
                $typed['name'],
                // A name typed beside the tick is the answer (VenueTeamNames::checked())
                later: $typed['later'],
            );
        }

        return $teams;
    }

    /**
     * An event of pairs and teams only wants one answer - a partner, or "I don't know yet" - once the partner step asked
     * (only for the rounds it asked about: those are the ones in the form)
     *
     * @param array<string, array{members: list<array{name: string, pick: string}>, name: string, later: bool}> $typedTeams
     * @param list<VenueTeam> $teams
     */
    private static function firstUnanswered(array $typedTeams, null|VenueEvent $event, array $teams): null|string
    {
        if ($event === null || $event->teamsOnly === false || $event->teamRounds === []) {
            return null;
        }

        $later = array_any($event->teamRounds, static fn (VenueTeamRound $round): bool => $typedTeams[$round->id]['later'] ?? false);
        $asked = array_values(array_filter($event->teamRounds, static fn (VenueTeamRound $round): bool => isset($typedTeams[$round->id])));

        return self::nameSomebody($teams) || $later ? null : ($asked[0] ?? $event->teamRounds[0])->id;
    }

    /**
     * @param list<VenueTeam> $teams
     */
    private static function nameSomebody(array $teams): bool
    {
        return array_any($teams, static fn (VenueTeam $team): bool => array_any(
            $team->members,
            static fn (OnlineJoinMember $member): bool => $member->pickedPlayerId !== null || VenueCheckInRepeat::normalized($member->name) !== '',
        ));
    }

    /**
     * Whom a waiting check-in named - as they typed it, never the organiser's spelling
     *
     * @return list<array{round: string, names: list<string>}>
     */
    private function partnersOf(OnlineCheckInRequest $waiting): array
    {
        $partners = [];

        foreach ($waiting->teams() as $team) {
            // "I don't know yet" - nobody to say
            if ($team->members === []) {
                continue;
            }

            try {
                $round = $this->competitionRoundRepository->get($team->roundId);
            } catch (CompetitionRoundNotFound) {
                continue;
            }

            $partners[] = ['round' => $round->name, 'names' => array_map(static fn (OnlineJoinMember $member): string => $member->name, $team->members)];
        }

        return $partners;
    }

    private static function teamField(string $roundId, int|string $field): string
    {
        return 'team_' . $roundId . '_' . $field;
    }

    /**
     * @return list<VenueMatchChoice>
     */
    private static function matchChoices(VenueAccountOffer $offer): array
    {
        return array_map(static fn (VenueNameCandidate $candidate): VenueMatchChoice => new VenueMatchChoice($offer->tokenOf($candidate), $candidate->name), $offer->offered);
    }

    /**
     * "Is this you?"'s answer: a name's token (VenueAccountOffer) or "None of these, I'm new" - anything else is no answer
     */
    private static function matchOf(Request $request): null|string
    {
        $match = $request->request->getString('match');

        return $match === CheckInToVenue::MATCH_NEW || preg_match('/^[0-9a-f]{24}$/', $match) === 1 ? $match : null;
    }

    private static function fieldOf(VenueCheckInRefused $refused): string
    {
        return match ($refused->refusal) {
            VenueCheckInRefusal::PartnerIsYou, VenueCheckInRefusal::PartnerTwice, VenueCheckInRefusal::PartnerNameTooLong => self::teamField((string) $refused->roundId, (int) $refused->partner),
            VenueCheckInRefusal::TeamNameTooLong => self::teamField((string) $refused->roundId, 'name'),
            VenueCheckInRefusal::Door => 'passcode',
            VenueCheckInRefusal::NameMissing, VenueCheckInRefusal::NameTooLong, VenueCheckInRefusal::NameWaiting => 'name',
            VenueCheckInRefusal::NotNow => 'event',
            VenueCheckInRefusal::WhichOneIsYou => 'match',
            VenueCheckInRefusal::Expired, VenueCheckInRefusal::AccountRequired, VenueCheckInRefusal::NotOnList, VenueCheckInRefusal::TooMany => 'form',
        };
    }

    /**
     * `?k=<door key>` (the venue's QR code, VenueDoorKeys): the key goes into its short-lived cookie for the venue's pages
     * - only its shape is checked, so this answer tells nothing about it - and the browser goes on to the same address
     * without it (other parameters kept), before any page with analytics or a link exists. Nothing referred from here.
     */
    public static function withoutKeyInAddress(Request $request, OnlineVenueCookie $cookie, string $slug, string $pageUrl): Response
    {
        $key = $request->query->get(VenueDoorKeys::QUERY_PARAMETER);
        $query = $request->query->all();
        unset($query[VenueDoorKeys::QUERY_PARAMETER]);
        $response = new RedirectResponse($pageUrl . ($query !== [] ? '?' . http_build_query($query) : ''), Response::HTTP_FOUND);

        if (is_string($key) && OnlineToken::looksValid($key)) {
            $cookie->rememberKey($response, $slug, $key);
        }

        $response = self::private($response);
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * What somebody brings to the door of one event: the typed passcode, the QR code's key ($withKey: unless the door
     * just refused it), a guest's remembered device (its signature checked), the signed-in player and whether they host it
     */
    private function credentialsOf(Request $request, OnlineVenue $venue, null|PlayerProfile $profile, string $competitionId, string $passcode, bool $withKey = true): VenueDoorCredentials
    {
        $known = $profile === null ? $this->cookie->known($request, $venue->id->toString()) : null;

        return new VenueDoorCredentials(
            passcode: $passcode,
            doorKey: $withKey ? OnlineVenueCookie::readKey($request) : null,
            playerId: $profile?->playerId,
            host: $profile !== null && $this->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId),
            rememberedCheckInId: $known['checkInId'] ?? null,
            rememberedSince: $known['issuedAt'] ?? null,
        );
    }

    /**
     * The door of each open event as this visitor meets it
     *
     * @param list<VenueEvent> $events
     * @return array<string, VenueDoorOfEvent>
     */
    private function doorsOf(Request $request, OnlineVenue $venue, array $events, null|PlayerProfile $profile, bool $withKey = true): array
    {
        $doors = [];
        $now = $this->clock->now();

        foreach ($events as $event) {
            $policy = $venue->doorOf($this->competitionRepository->get($event->competitionId));
            $credentials = $this->credentialsOf($request, $venue, $profile, $event->competitionId, '', $withKey);
            $doors[$event->competitionId] = new VenueDoorOfEvent($policy, $this->door->assess($venue, $policy, $event->competitionId, $credentials, $now));
        }

        return $doors;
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
