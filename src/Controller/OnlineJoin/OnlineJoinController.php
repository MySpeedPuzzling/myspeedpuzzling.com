<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineJoin;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineJoinOutcome;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCookie;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinedView;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\OnlineJoinRefusal;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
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
 * The join page of an online competition (docs/features/online-competitions/join-link.md §3.4) - who holds the event's
 * join link joins one of its open rounds on one phone-first screen: the round (a segmented control when several are
 * open - links, so the form is always the chosen round's), "You" (signed in) or a name (guest), the partners of a
 * pair/team (typed names; a signed-in joiner may pick from their co-puzzlers - a request, D5), an optional pair/team
 * name, the country, an optional e-mail (D7) and, for guests only, Turnstile. A POST joins (JoinOnlineRound) and
 * redirects to the "You're in" view of the same page (`?joined=<round>`), or answers 422: the form with the mistake
 * next to its field, or the state page (link off, joining closed...). Full page (never the modal frame), plain form
 * post (`data-turbo="false"`: the Turnstile widget's token is single use and the answer is a whole page either way).
 *
 * Works for a draft event (the token is the right, as with personal links) - nothing public links it. An unknown or
 * dead link answers a friendly 404. Never cached or indexed, no Referer leaves it (`no-store`, `noindex`,
 * `Referrer-Policy: same-origin`); the route name starts with `online_join` - OnlineTokenRedactor keeps the token (and
 * the cookie's personal link) out of the logs and Sentry. Rate limited per IP, per event and per typed address, after
 * Turnstile (`online_join_*` limiters). After a join the browser keeps the joiner's personal link (OnlineJoinCookie) -
 * a second round joins the same participant, the page shows their link again; "Not you?" forgets it.
 */
final class OnlineJoinController extends AbstractController
{
    public const string TURNSTILE_ACTION = 'online_join';
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly GetCompetitionParticipants $getCompetitionParticipants,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineJoinCoPuzzlers $coPuzzlers,
        private readonly OnlineJoinedView $joinedView,
        private readonly OnlineJoinCookie $cookie,
        private readonly TurnstileVerifier $turnstile,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly RateLimiterFactoryInterface $onlineJoinIpLimiter,
        private readonly RateLimiterFactoryInterface $onlineJoinEventLimiter,
        private readonly RateLimiterFactoryInterface $onlineJoinEmailLimiter,
        private readonly VenueDoor $venueDoor,
        private readonly AdvanceSolving $advanceSolving,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pripojit/{token}',
            'en' => '/en/join/{token}',
            'es' => '/es/join/{token}',
            'ja' => '/ja/join/{token}',
            'fr' => '/fr/join/{token}',
            'de' => '/de/join/{token}',
        ],
        name: 'online_join_page',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        $response = $this->handle($request, $token);

        // The cookie is a guest's only (join-link.md "As built: Stream C"): one pointing at a row linked to a player -
        // set before that rule, or the guest claimed the row later - is never used, and goes
        if ($this->cookiePointsAtAPlayersRow($request) && $this->cookieIsSetOn($response) === false) {
            $this->cookie->forget($response, $token);
        }

        return $response;
    }

    private function handle(Request $request, string $token): Response
    {
        $competition = $this->competitionRepository->findByOnlineJoinToken($token);

        if ($competition === null || EventIsOnline::of($competition) === false) {
            return $this->statePage(null, OnlineJoinRefusal::LinkOff, Response::HTTP_NOT_FOUND);
        }

        $pageUrl = $this->generateUrl('online_join_page', ['token' => $token]);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $known = $this->knownParticipant($request, $competition, $profile);

        if ($request->isMethod('POST') && $request->request->getString('action') === 'forget') {
            $response = $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            $this->cookie->forget($response, $token);

            return $this->private($response);
        }

        $now = $this->clock->now();
        $onlineRounds = $this->onlineRoundRepository->ofCompetition($competition->id->toString());
        $openRounds = array_values(array_filter($onlineRounds, static fn (OnlineRound $onlineRound): bool => OnlineJoinWindow::isOpen($onlineRound, $now)));
        // Over, and still open to whoever solves it offline (venue-parts.md §7) - after the rounds to come
        $mayRegister = $known !== null || $competition->registrationManaged === false || $competition->registrationAvailability($now, true) === RegistrationAvailability::Open;
        $lateRounds = $mayRegister ? array_values(array_filter($onlineRounds, $this->advanceSolving->takesJoinersAfterTheRound(...))) : [];
        $openRounds = [...$openRounds, ...array_values(array_filter($lateRounds, static fn (OnlineRound $onlineRound): bool => in_array($onlineRound, $openRounds, true) === false))];
        $joinedRoundIds = $known !== null ? $this->joinedView->roundIdsOf($known) : [];
        $roundsToJoin = array_values(array_filter($openRounds, static fn (OnlineRound $onlineRound): bool => in_array($onlineRound->round->id->toString(), $joinedRoundIds, true) === false));

        $values = [];
        $errors = [];
        // The organisation's venue door rules the join link too (venue.md §3 "As built: the door", Jan 2026-12-21):
        // only its list = no joining by link, accounts only = a guest signs in first. JoinOnlineRoundHandler decides it
        // again under the lock; here it only spares the form and the limits.
        $doorRefusal = $this->venueDoor->joinLinkRefusal($competition, $profile !== null);

        if ($request->isMethod('POST') && $doorRefusal !== null) {
            return $this->statePage($competition, $doorRefusal, Response::HTTP_UNPROCESSABLE_ENTITY, pageUrl: $pageUrl);
        }

        if ($request->isMethod('POST')) {
            $values = $this->submittedValues($request);
            $chosen = $this->chosenRound($openRounds, $values['round']);

            if ($chosen === null) {
                // The round closed (or left the link) while the page was open
                return $this->statePage($competition, $this->closedReason($onlineRounds, $values['round'], $now), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $errors = $this->checkRequest($request, $profile, $competition, $values);

            if ($errors === []) {
                try {
                    $outcome = $this->join($request, $competition, $chosen, $token, $profile, $known, $values);

                    $response = $this->redirect($pageUrl . '?joined=' . $outcome->roundId, Response::HTTP_SEE_OTHER);

                    // Only a guest's browser keeps the link: a signed-in player has their account, and a shared
                    // computer must not hand their link to whoever comes after them
                    if ($profile === null) {
                        $participant = $this->participantRepository->get($outcome->participantId);

                        if ($participant->onlineToken !== null && $participant->player === null) {
                            $this->cookie->remember($response, $token, $participant->onlineToken);
                        }
                    }

                    return $this->private($response);
                } catch (OnlineJoinRefused $refused) {
                    if ($refused->refusal === OnlineJoinRefusal::AlreadyJoined) {
                        return $this->private($this->redirect($pageUrl . '?joined=' . $chosen->round->id->toString(), Response::HTTP_SEE_OTHER));
                    }

                    if ($refused->refusal->isAboutTheForm() === false) {
                        return $this->statePage($competition, $refused->refusal, Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    $errors[$refused->memberIndex === null ? self::fieldOf($refused->refusal) : 'member_' . $refused->memberIndex] = 'online_join.refusal.' . $refused->refusal->value;
                }
            }
        }

        // "You're in": right after a join, or when this browser's participant joined every round open now
        $joinedRoundId = $request->query->getString('joined');

        if ($request->isMethod('GET') && $known !== null && ($joinedRoundId !== '' || ($roundsToJoin === [] && $joinedRoundIds !== []))) {
            $shownRoundId = in_array($joinedRoundId, $joinedRoundIds, true) ? $joinedRoundId : ($joinedRoundIds === [] ? null : $joinedRoundIds[count($joinedRoundIds) - 1]);

            if ($shownRoundId !== null) {
                return $this->private($this->render('online_join/joined.html.twig', [
                    'competition' => $competition,
                    'joined' => $this->joinedView->of($known, $shownRoundId),
                    'rounds_to_join' => $roundsToJoin,
                    'page_url' => $pageUrl,
                    'signed_in' => $profile !== null,
                    'just_joined' => $joinedRoundId !== '',
                ]));
            }
        }

        // A refused POST shows its form again - also for a round this visitor is in meanwhile (the mistake stands next
        // to it, e.g. too many tries), never a 200 state page
        $formRounds = $roundsToJoin;
        $posted = $values !== [] ? $this->chosenRound($openRounds, $values['round']) : null;

        if ($posted !== null && $this->chosenRound($formRounds, $posted->round->id->toString()) === null) {
            $formRounds[] = $posted;
        }

        if ($formRounds === []) {
            return $this->statePage($competition, $openRounds === [] ? $this->closedReason($onlineRounds, null, $now) : OnlineJoinRefusal::AlreadyJoined, Response::HTTP_OK, $known);
        }

        // Who is in already still sees "You're in" above; nobody else gets the form the door would refuse
        if ($doorRefusal !== null) {
            return $this->statePage($competition, $doorRefusal, Response::HTTP_OK, $known, $pageUrl);
        }

        $chosen = $this->chosenRound($formRounds, $values['round'] ?? $request->query->getString('round')) ?? $formRounds[0];

        $response = $this->render('online_join/page.html.twig', [
            'competition' => $competition,
            'rounds' => $formRounds,
            'chosen' => $chosen,
            'partner_slots' => self::partnerSlots($chosen),
            // "Can't be there? Solve it offline" - and after the round the only way
            'offline' => $this->advanceSolving->windowForJoiners($chosen),
            'profile' => $profile,
            'viewer_name' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : null,
            'known' => $profile === null ? $known : null,
            'joined_rounds' => $joinedRoundIds,
            'co_puzzlers' => $profile !== null && $chosen->round->category !== RoundCategory::Solo ? $this->coPuzzlers->offeredTo($profile->playerId) : [],
            'countries' => CountryCode::choices($request->getLocale()),
            'values' => $values + [
                'country' => $profile->country ?? self::countryFromLanguage($request),
                'name' => $known->name ?? '',
            ],
            'errors' => $errors,
            'turnstile_site_key' => $profile === null && $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'page_url' => $pageUrl,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ]);

        if ($request->isMethod('POST')) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->private($response);
    }

    /**
     * @param array{round: string, name: string, country: string, email: string, team_name: string, members: list<array{name: string, pick: string}>} $values
     */
    private function join(
        Request $request,
        Competition $competition,
        OnlineRound $chosen,
        string $token,
        null|PlayerProfile $profile,
        null|CompetitionParticipant $known,
        array $values,
    ): OnlineJoinOutcome {
        $offered = $profile !== null ? $this->coPuzzlers->offeredTo($profile->playerId) : [];
        $members = [];

        foreach ($values['members'] as $member) {
            $pick = $member['pick'] !== '' && isset($offered[$member['pick']]) ? $member['pick'] : null;
            $name = $pick !== null ? $offered[$pick] : $member['name'];

            if ($pick === null && trim($name) === '') {
                // An empty optional field
                continue;
            }

            $members[] = new OnlineJoinMember($name, $pick);
        }

        try {
            $envelope = $this->messageBus->dispatch(new JoinOnlineRound(
                competitionId: $competition->id->toString(),
                roundId: $chosen->round->id->toString(),
                joinToken: $token,
                playerId: $profile?->playerId,
                joinerName: $profile === null ? $values['name'] : null,
                country: $values['country'],
                members: $members,
                teamName: $values['team_name'],
                email: $values['email'],
                knownParticipantToken: $profile === null ? $known?->onlineToken : null,
                locale: $request->getLocale(),
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            throw $previous instanceof OnlineJoinRefused ? $previous : $failed;
        }

        $outcome = $envelope->last(HandledStamp::class)?->getResult();
        assert($outcome instanceof OnlineJoinOutcome);

        return $outcome;
    }

    /**
     * The checks before anything is sent: the page's CSRF token, Turnstile (guests only), then the limits - a person's
     * Turnstile token is never used up on a mistake of the form, a limit never counts a refused robot.
     *
     * @param array{round: string, name: string, country: string, email: string, team_name: string, members: list<array{name: string, pick: string}>} $values
     * @return array<string, string> field => translation key
     */
    private function checkRequest(Request $request, null|PlayerProfile $profile, Competition $competition, array $values): array
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return ['form' => 'online_join.error.expired'];
        }

        if ($profile === null && trim($values['name']) === '') {
            return ['name' => 'online_join.refusal.name_missing'];
        }

        if (ParticipantEmail::read($values['email']) === false) {
            return ['email' => 'online_join.refusal.email_invalid'];
        }

        if ($profile === null && $this->turnstile->isOn()) {
            $verdict = $this->turnstile->verify(
                $request->request->getString('cf-turnstile-response'),
                self::TURNSTILE_ACTION,
                $request->getHost(),
                $request->getClientIp(),
            );

            if ($verdict !== TurnstileVerdict::Passed) {
                return ['form' => $verdict === TurnstileVerdict::Unavailable ? 'online_join.error.check_unavailable' : 'online_join.error.check_failed'];
            }
        }

        $limits = [
            // The address as the venue's limits know it (an IPv6 client by its /64): one bucket with the venue's door
            $this->onlineJoinIpLimiter->create(OnlineVenueAttempts::addressOf($request->getClientIp())),
            $this->onlineJoinEventLimiter->create($competition->id->toString()),
        ];
        $email = ParticipantEmail::read($values['email']);

        if (is_string($email)) {
            $limits[] = $this->onlineJoinEmailLimiter->create($email);
        }

        foreach ($limits as $limiter) {
            if ($limiter->consume()->isAccepted() === false) {
                return ['form' => 'online_join.error.too_many'];
            }
        }

        return [];
    }

    /**
     * @return array{round: string, name: string, country: string, email: string, team_name: string, members: list<array{name: string, pick: string}>}
     */
    private function submittedValues(Request $request): array
    {
        $members = [];
        $submitted = $request->request->all('members');

        for ($index = 0; $index < OnlineJoinPartnerSlots::MAX; $index++) {
            $member = $submitted[$index] ?? null;
            $members[] = [
                'name' => is_array($member) && is_string($member['name'] ?? null) ? $member['name'] : '',
                'pick' => is_array($member) && is_string($member['pick'] ?? null) ? $member['pick'] : '',
            ];
        }

        // Trailing empty slots say nothing
        while ($members !== [] && $members[array_key_last($members)] === ['name' => '', 'pick' => '']) {
            array_pop($members);
        }

        return [
            'round' => $request->request->getString('round'),
            'name' => $request->request->getString('name'),
            'country' => $request->request->getString('country'),
            'email' => $request->request->getString('email'),
            'team_name' => $request->request->getString('team_name'),
            'members' => $members,
        ];
    }

    /**
     * @param list<OnlineRound> $rounds
     */
    private function chosenRound(array $rounds, string $roundId): null|OnlineRound
    {
        foreach ($rounds as $onlineRound) {
            if ($onlineRound->round->id->toString() === $roundId) {
                return $onlineRound;
            }
        }

        return null;
    }

    /**
     * Why nothing (or not this round) can be joined: a round that is offered but whose clock moved on = joining closed, or
     * over once all of them are; else no round is open on the link
     *
     * @param list<OnlineRound> $onlineRounds
     */
    private function closedReason(array $onlineRounds, null|string $roundId, \DateTimeImmutable $now): OnlineJoinRefusal
    {
        $reason = OnlineJoinRefusal::RoundNotOpen;

        foreach ($onlineRounds as $onlineRound) {
            if ($onlineRound->joinOpen && ($roundId === null || $roundId === '' || $onlineRound->round->id->toString() === $roundId) && OnlineJoinWindow::clockAllows($onlineRound, $now) === false) {
                $reason = OnlineJoinWindow::refusalOf($onlineRound, $now);

                if ($reason === OnlineJoinRefusal::JoiningClosed) {
                    return $reason;
                }
            }
        }

        return $reason;
    }

    /**
     * The participant this visitor is at the event: the signed-in player's live row, else the one whose personal link
     * this browser's join cookie holds (only a live row of this very event)
     */
    private function knownParticipant(Request $request, Competition $competition, null|PlayerProfile $profile): null|CompetitionParticipant
    {
        if ($profile !== null) {
            $connections = $this->getCompetitionParticipants->getPlayerConnections($competition->id->toString(), $profile->playerId);

            return $connections === [] ? null : $this->participantRepository->get($connections[0]);
        }

        $token = OnlineJoinCookie::read($request);

        if ($token === null) {
            return null;
        }

        try {
            $participant = $this->participantRepository->getByOnlineToken($token);
        } catch (OnlineLinkNotFound) {
            return null;
        }

        if ($participant->isDeleted() || $participant->player !== null || $participant->competition->id->equals($competition->id) === false) {
            return null;
        }

        return $participant;
    }

    private function cookiePointsAtAPlayersRow(Request $request): bool
    {
        $participantToken = OnlineJoinCookie::read($request);

        if ($participantToken === null) {
            return false;
        }

        try {
            return $this->participantRepository->getByOnlineToken($participantToken)->player !== null;
        } catch (OnlineLinkNotFound) {
            return false;
        }
    }

    private function cookieIsSetOn(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === OnlineJoinCookie::NAME) {
                return true;
            }
        }

        return false;
    }

    private function statePage(null|Competition $competition, OnlineJoinRefusal $state, int $status, null|CompetitionParticipant $known = null, null|string $pageUrl = null): Response
    {
        $response = $this->render('online_join/state.html.twig', [
            'competition' => $competition,
            'state' => $state->value,
            'known' => $known,
            // A door for accounts only: sign in, then back to this link
            'login_url' => $state === OnlineJoinRefusal::AccountRequired && $pageUrl !== null ? $this->generateUrl('login', ['return' => $pageUrl]) : null,
        ], new Response(status: $status));

        return $this->private($response);
    }

    private function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    private static function fieldOf(OnlineJoinRefusal $refusal): string
    {
        return match ($refusal) {
            OnlineJoinRefusal::NameMissing, OnlineJoinRefusal::NameTooLong => 'name',
            OnlineJoinRefusal::TeamNameTooLong => 'team_name',
            OnlineJoinRefusal::EmailInvalid => 'email',
            default => 'members',
        };
    }

    private static function partnerSlots(OnlineRound $onlineRound): OnlineJoinPartnerSlots
    {
        return OnlineJoinPartnerSlots::of($onlineRound->round);
    }

    /**
     * The country of the browser's languages (`cs-CZ` → `cz`) - only a guess the joiner sees and may change, no IP
     * geolocation (like the profile's country guess)
     */
    private static function countryFromLanguage(Request $request): string
    {
        foreach ($request->getLanguages() as $language) {
            $parts = preg_split('/[-_]/', $language);

            if (is_array($parts) && isset($parts[1]) && CountryCode::fromCode($parts[1]) !== null) {
                return strtolower($parts[1]);
            }
        }

        return '';
    }
}
