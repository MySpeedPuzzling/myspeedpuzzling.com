<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunState;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7) - the steps from "Prepare"
 * to "Sent", driven in the browser (assets/controllers/advance_run_controller.js, assets/online/advance_flow.js). Reached
 * from the card on the personal link; the link's token is the right, as on that page. Whoever may not solve this round in
 * advance gets the same kindly 404 as for a link that opens nothing. The page never names the puzzle.
 */
final class AdvanceRunPageController extends AbstractController
{
    public function __construct(
        private readonly OnlineAccess $onlineAccess,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly AdvanceSolving $advanceSolving,
        private readonly AdvanceRunState $advanceRunState,
        private readonly CompetitionParticipantRoundRepository $participantRoundRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/soutezit/{token}/predem/{roundId}',
            'en' => '/en/compete/{token}/advance/{roundId}',
            'es' => '/es/compete/{token}/advance/{roundId}',
            'ja' => '/ja/compete/{token}/advance/{roundId}',
            'fr' => '/fr/compete/{token}/advance/{roundId}',
            'de' => '/de/compete/{token}/advance/{roundId}',
        ],
        name: 'compete_advance',
        methods: ['GET'],
    )]
    public function __invoke(string $token, string $roundId): Response
    {
        $onlineRound = CanonicalUuid::isValid($roundId) ? $this->onlineRoundRepository->ofRound(strtolower($roundId)) : null;

        try {
            $access = $this->onlineAccess->forToken($token);
        } catch (OnlineLinkNotFound) {
            $access = null;
        }

        if (
            $access === null
            || $onlineRound === null
            || $onlineRound->round->competition->id->equals($access->competition->id) === false
            || $this->advanceSolving->isKnownTo($onlineRound, $access->participant) === false
        ) {
            return self::private($this->render('compete/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $memberRound = $this->participantRoundRepository->findOfParticipantInRound($access->participant->id->toString(), $onlineRound->round->id->toString());
        $window = AdvanceWindow::of($onlineRound, $this->clock->now());
        $run = $this->advanceSolving->runOf($onlineRound->round->id->toString(), $access->participant);
        $parameters = ['token' => $token, 'roundId' => $onlineRound->round->id->toString()];

        return self::private($this->render('compete/advance.html.twig', [
            'participant' => $access->participant,
            'competition' => $access->competition,
            'round' => $onlineRound->round,
            // A pair/team has one run for all of them - said before the start
            'team' => $memberRound === null ? null : OnlineEntryHolder::teamOf($memberRound),
            'state' => [
                'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
                ...$this->advanceRunState->of($onlineRound, $access->participant),
            ],
            'advance_from' => $onlineRound->advanceFrom,
            'urls' => [
                'time' => $this->generateUrl('online_time'),
                'state' => $this->generateUrl('compete_api_advance_state', $parameters),
                'prepare' => $this->generateUrl('compete_api_advance_prepare', $parameters),
                'start' => $this->generateUrl('compete_api_advance_start', $parameters),
                'events' => $this->generateUrl('compete_api_advance_events', $parameters),
                'media' => $this->generateUrl('compete_api_advance_media', $parameters),
                'send' => $this->generateUrl('compete_api_advance_send', $parameters),
                'firstTry' => $this->generateUrl('compete_api_advance_first_try', $parameters),
            ],
            // The round is over: nothing to keep secret, and the pictures' days count from the sending
            'is_after' => $window->isAfter || $window->isAfterTheRound($run?->startedAtMs),
            'last_day' => $window->lastDay,
            'retention_days' => PruneOnlineMediaHandler::TIMELAPSE_RETENTION_DAYS,
        ]));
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
