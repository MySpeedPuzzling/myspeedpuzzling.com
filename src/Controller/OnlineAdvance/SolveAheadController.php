<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\TurnstileVerdict;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The private address of a round that can be solved in advance (docs/features/online-competitions/venue-parts.md §7): type
 * your name, a host says yes. It tells nothing of who takes part - the same words for every name, known or not - and of
 * the round only its event and its own name. A signed-in player whose own row is in the round goes straight to their
 * personal link. Renewed or closed, and while no round can be recorded here (AdvanceSolving::isRecordingPossible() - the
 * privacy policy says nothing of the typed name then, venue.md §7): the neutral 404 of an address that never was.
 */
final class SolveAheadController extends AbstractController
{
    public const string TURNSTILE_ACTION = 'online_advance';
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly AdvanceSolving $advanceSolving,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TurnstileVerifier $turnstile,
        private readonly RateLimiterFactoryInterface $onlineAdvanceIpLimiter,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/resit-predem/{token}',
            'en' => '/en/solve-ahead/{token}',
            'es' => '/es/solve-ahead/{token}',
            'ja' => '/ja/solve-ahead/{token}',
            'fr' => '/fr/solve-ahead/{token}',
            'de' => '/de/solve-ahead/{token}',
        ],
        name: 'online_advance_ask',
        requirements: ['token' => '[1-9A-HJ-NP-Za-km-z]{22}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        $onlineRound = $this->onlineRoundRepository->ofAdvanceToken($token);

        if (
            $onlineRound === null
            || $onlineRound->advanceAccess !== OnlineAdvanceAccess::Link
            || $this->advanceSolving->isRecordingPossible($onlineRound) === false
            || AdvanceWindow::of($onlineRound, $this->clock->now())->isOpen() === false
        ) {
            return self::private($this->render('online_advance/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $name = $request->request->getString('name');
        $error = $request->isMethod('POST') ? $this->problem($request, $profile !== null, $name) : null;

        if ($request->isMethod('POST') && $error === null) {
            $waitToken = OnlineToken::generate();

            try {
                $personalToken = $this->messageBus->dispatch(new AskToSolveInAdvance(
                    requestId: Uuid::uuid7()->toString(),
                    competitionId: $onlineRound->round->competition->id->toString(),
                    roundId: $onlineRound->round->id->toString(),
                    typedName: $profile === null ? $name : null,
                    playerId: $profile?->playerId,
                    waitToken: $waitToken,
                ))->last(HandledStamp::class)?->getResult();

                return self::private(is_string($personalToken)
                    ? $this->redirectToRoute('compete_page', ['token' => $personalToken], Response::HTTP_SEE_OTHER)
                    : $this->redirectToRoute('online_advance_wait', ['waitToken' => $waitToken], Response::HTTP_SEE_OTHER));
            } catch (OnlineAdvanceRefused) {
                $error = 'name';
            }
        }

        return self::private($this->render('online_advance/ask.html.twig', [
            'competition' => $onlineRound->round->competition,
            'round' => $onlineRound->round,
            'from' => $onlineRound->advanceFrom,
            'page_url' => $this->generateUrl('online_advance_ask', ['token' => $token]),
            'viewer_name' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : null,
            'name' => $name,
            'error' => $error,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'turnstile_action' => self::TURNSTILE_ACTION,
            'turnstile_site_key' => $profile === null && $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
        ], $request->isMethod('POST') ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));
    }

    /**
     * @return null|'expired'|'name'|'check_failed'|'too_many'
     */
    private function problem(Request $request, bool $signedIn, string $name): null|string
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return 'expired';
        }

        if ($signedIn === false && (trim($name) === '' || mb_strlen(trim($name)) > OnlineAdvanceRequest::NAME_MAX_LENGTH)) {
            return 'name';
        }

        if ($this->onlineAdvanceIpLimiter->create(OnlineVenueAttempts::addressOf($request->getClientIp()))->consume()->isAccepted() === false) {
            return 'too_many';
        }

        if ($signedIn === false && $this->turnstile->isOn()) {
            $verdict = $this->turnstile->verify($request->request->getString('cf-turnstile-response'), self::TURNSTILE_ACTION, $request->getHost(), $request->getClientIp());

            if ($verdict !== TurnstileVerdict::Passed) {
                return 'check_failed';
            }
        }

        return null;
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
