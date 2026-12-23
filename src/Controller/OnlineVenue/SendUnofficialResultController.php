<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Message\SendUnofficialResult;
use SpeedPuzzling\Web\Query\GetUnofficialResultRounds;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\UnofficialResults\SentUnofficialResult;
use SpeedPuzzling\Web\Results\UnofficialResults\UnofficialResultRound;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultDispatcher;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use SpeedPuzzling\Web\Value\UnofficialResultInput;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\VenueAttempt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Send your time" on the online venue (docs/features/online-competitions/venue-parts.md §5 "Steps of the absent one"):
 * somebody who was not at the live round sends their time afterwards. One phone-first page:
 * - the rounds of the organisation's public online events that take unofficial results now (GetUnofficialResultRounds
 *   - names only, never a puzzle); none = a calm line, the form not shown;
 * - the form: the round, the passcode (the ticket, as at the check-in - its limits, OnlineVenueAttempts; whether check-in
 *   is open does not matter, attemptLateTime()), the name (a
 *   signed-in player's own; a pair's / team's partners typed), the time or "I did not finish" + the pieces placed, an
 *   optional photo and a note for the hosts; Turnstile for guests;
 * - what this browser / account sent (GetUnofficialRoundResults::ofSender()): waiting, accepted, refused - "Change" while
 *   not accepted and the window is open, and the way to the normal "Add time" form (unofficial results never reach the
 *   player's profile by themselves).
 * A guest's browser keeps the sender key (OnlineVenueCookie `msp_unofficial`, the rows hold its hash). A POST answers
 * 303 here (`?sent=1`), a refusal re-renders with 422 - never a 200. Plain multipart form (`data-turbo="false"`:
 * Turnstile's token is single use). Never cached or indexed, route name `online_venue*` (cookie secrets redacted, the
 * body withheld from Sentry).
 */
final class SendUnofficialResultController extends AbstractController
{
    // The venue's own check (one Turnstile widget for the venue's pages)
    public const string TURNSTILE_ACTION = OnlineVenueController::TURNSTILE_ACTION;
    // The venue's stateless token (a guest's page opens no session)
    public const string CSRF_TOKEN_ID = OnlineVenueController::CSRF_TOKEN_ID;

    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly GetUnofficialResultRounds $getUnofficialResultRounds,
        private readonly GetUnofficialRoundResults $getUnofficialRoundResults,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineVenueCookie $cookie,
        private readonly OnlineVenueAttempts $attempts,
        private readonly TurnstileVerifier $turnstile,
        private readonly UnofficialResultDispatcher $dispatcher,
        private readonly UnofficialResultPhotos $photos,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/hrat/{slug}/poslat-cas',
            'en' => '/en/play/{slug}/send-your-time',
            'es' => '/es/play/{slug}/send-your-time',
            'ja' => '/ja/play/{slug}/send-your-time',
            'fr' => '/fr/play/{slug}/send-your-time',
            'de' => '/de/play/{slug}/send-your-time',
        ],
        name: 'online_venue_send_time',
        requirements: ['slug' => OnlineVenueLinkController::SLUG_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $slug): Response
    {
        $venue = $this->venueRepository->findBySlug($slug);

        if ($venue === null) {
            return self::private($this->render('online_venue/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $pageUrl = $this->generateUrl('online_venue_send_time', ['slug' => $venue->slug]);

        if ($slug !== $venue->slug) {
            return self::private($this->redirect($pageUrl, Response::HTTP_MOVED_PERMANENTLY));
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $senderKey = $this->cookie->senderKey($request);
        $rounds = $this->getUnofficialResultRounds->ofOrganization($venue->organization->id->toString(), $this->clock->now());
        $values = ['round' => '', 'names' => [], 'hours' => '', 'minutes' => '', 'seconds' => '', 'unfinished' => false, 'pieces_placed' => '', 'note' => ''];
        $errors = [];

        if ($request->isMethod('POST')) {
            $values = self::valuesOf($request);
            $round = self::roundOf($rounds, $values['round']);
            $errors = $this->checkRequest($request, $venue, $profile, $round);

            if ($errors === [] && $round !== null) {
                $input = UnofficialResultInput::fromPost($request->request);
                $names = $profile !== null
                    // A signed-in player is themselves - their partners are typed
                    ? [PlayerDisplayName::of($profile->playerName, $profile->code), ...array_slice($input->names, 1)]
                    : $input->names;
                $photo = self::photoOf($request);
                $key = $senderKey ?? OnlineToken::generate();

                // A photo that is no image, too large or too many pixels: refused before anything is dispatched
                $refusal = $photo !== null && $this->photos->isAcceptable($photo) === false
                    ? UnofficialResultRefusal::PhotoUnreadable
                    : $this->dispatcher->dispatch(new SendUnofficialResult(
                        resultId: Uuid::uuid7()->toString(),
                        venueId: $venue->id->toString(),
                        competitionId: $round->competitionId,
                        roundId: $round->roundId,
                        passcode: $request->request->getString('passcode'),
                        playerId: $profile?->playerId,
                        senderKey: $key,
                        names: $names,
                        seconds: $input->seconds,
                        piecesPlaced: $input->piecesPlaced,
                        note: $input->note,
                        photo: $photo,
                    ));

                if ($refusal === null) {
                    $response = $this->redirect($pageUrl . '?sent=1', Response::HTTP_SEE_OTHER);

                    if ($senderKey === null) {
                        $this->cookie->rememberSender($response, $venue->slug, $key);
                    }

                    return self::private($response);
                }

                $errors = [self::fieldOf($refusal) => $refusal->translationKey()];
            }
        }

        $openRoundIds = array_map(static fn (UnofficialResultRound $round): string => $round->roundId, $rounds);
        $sent = $this->getUnofficialRoundResults->ofSender($venue->organization->id->toString(), $profile?->playerId, $senderKey, $openRoundIds);

        // "Change" of an earlier one fills the form with it
        $changing = self::sentOf($sent, $request->query->getString('change'));

        if ($request->isMethod('GET') && $changing !== null && $changing->canChange()) {
            $values = [
                'round' => $changing->roundId,
                'names' => $changing->names,
                'hours' => $changing->seconds !== null ? (string) intdiv($changing->seconds, 3600) : '',
                'minutes' => $changing->seconds !== null ? (string) intdiv($changing->seconds % 3600, 60) : '',
                'seconds' => $changing->seconds !== null ? (string) ($changing->seconds % 60) : '',
                'unfinished' => $changing->piecesPlaced !== null,
                'pieces_placed' => $changing->piecesPlaced !== null ? (string) $changing->piecesPlaced : '',
                'note' => $changing->note ?? '',
            ];
        }

        $chosen = self::roundOf($rounds, $values['round']) ?? (count($rounds) === 1 ? $rounds[0] : null);

        return self::private($this->render('online_venue/send_time.html.twig', [
            'venue' => $venue,
            'rounds' => $rounds,
            'chosen_round' => $chosen,
            'sent' => $sent,
            'just_sent' => $request->isMethod('GET') && $request->query->getBoolean('sent'),
            'values' => $values,
            'errors' => $errors,
            'profile' => $profile,
            'viewer_name' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : null,
            'turnstile_site_key' => $profile === null && $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'page_url' => $pageUrl,
            'venue_url' => $this->generateUrl('online_venue_page', ['slug' => $venue->slug]),
            'login_url' => $this->generateUrl('login', ['return' => $pageUrl]),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ], $errors !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));
    }

    /**
     * @return array<string, string> field => translation key
     */
    private function checkRequest(Request $request, OnlineVenue $venue, null|PlayerProfile $profile, null|UnofficialResultRound $round): array
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return ['form' => 'online_venue.error.expired'];
        }

        if ($round === null) {
            return ['round' => 'unofficial_results.refusal.closed'];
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

        // Closing check-in stops only new arrivals: a late time needs the passcode, never an open check-in
        return match ($this->attempts->attemptLateTime($venue, $request->request->getString('passcode'), $request->getClientIp())) {
            VenueAttempt::Passed => [],
            VenueAttempt::Door => ['passcode' => UnofficialResultRefusal::Door->translationKey()],
            VenueAttempt::TooMany => ['form' => 'online_venue.error.too_many'],
        };
    }

    /**
     * @return array{round: string, names: list<string>, hours: string, minutes: string, seconds: string, unfinished: bool, pieces_placed: string, note: string}
     */
    private static function valuesOf(Request $request): array
    {
        $names = [];

        foreach ($request->request->all('names') as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return [
            'round' => $request->request->getString('round'),
            'names' => $names,
            'hours' => $request->request->getString('hours'),
            'minutes' => $request->request->getString('minutes'),
            'seconds' => $request->request->getString('seconds'),
            'unfinished' => $request->request->getBoolean('unfinished'),
            'pieces_placed' => $request->request->getString('pieces_placed'),
            'note' => $request->request->getString('note'),
        ];
    }

    /**
     * @param list<UnofficialResultRound> $rounds
     */
    private static function roundOf(array $rounds, string $roundId): null|UnofficialResultRound
    {
        foreach ($rounds as $round) {
            if ($roundId !== '' && strtolower($round->roundId) === strtolower($roundId)) {
                return $round;
            }
        }

        return null;
    }

    /**
     * @param list<SentUnofficialResult> $sent
     */
    private static function sentOf(array $sent, string $resultId): null|SentUnofficialResult
    {
        foreach ($sent as $result) {
            if ($resultId !== '' && strtolower($result->id) === strtolower($resultId)) {
                return $result;
            }
        }

        return null;
    }

    /**
     * The photo sent, or null when none was chosen. An upload that failed on the way (too large for PHP, cut off)
     * comes back as a file that is not valid - refused as unreadable, never saved without it unnoticed.
     */
    private static function photoOf(Request $request): null|UploadedFile
    {
        $photo = $request->files->get('photo');

        if ($photo instanceof UploadedFile === false || $photo->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        return $photo;
    }

    private static function fieldOf(UnofficialResultRefusal $refusal): string
    {
        return match ($refusal) {
            UnofficialResultRefusal::Door => 'passcode',
            UnofficialResultRefusal::NameMissing, UnofficialResultRefusal::TooManyNames => 'names',
            UnofficialResultRefusal::ResultMissing, UnofficialResultRefusal::ResultInvalid => 'result',
            UnofficialResultRefusal::PhotoUnreadable => 'photo',
            default => 'form',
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
