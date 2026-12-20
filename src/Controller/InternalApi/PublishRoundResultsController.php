<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\UnpublishRoundResults;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\InternalApi\RoundResultsJson;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Publishes / unpublishes a round's official results (internal-api.md "Round results") - the results desk's messages
 * PublishRoundResults / UnpublishRoundResults with the desk's pushes afterwards (OfficialResultsLiveUpdates; an unboxed
 * round's first publish lets its pictures out - the reveal push). The desk's optional "also reveal the hidden puzzles
 * the stopwatch missed" is not offered here. Publishing published results changes nothing; the first publish tells the
 * players with a finished result (once per round, ever). Answers RoundResultsJson.
 */
final class PublishRoundResultsController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly OfficialResultsLiveUpdates $liveUpdates,
        private readonly RoundResultsJson $roundResultsJson,
    ) {
    }

    #[Route(
        path: '/internal-api/rounds/{roundId}/{action}',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'action' => 'publish-results|unpublish-results'],
        methods: ['POST'],
    )]
    public function __invoke(string $roundId, string $action): JsonResponse
    {
        $round = $this->roundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $roundId = $round->id->toString();

        if ($action === 'publish-results') {
            // The first publish of an unboxed round lets its pictures out (world-series-rules.md §7) - read before the dispatch
            $picturesComeOut = $round->keepsPicturesUnboxed();

            $released = $this->messageBus->dispatch(new PublishRoundResults($competitionId, $roundId))->last(HandledStamp::class)?->getResult();
            $this->liveUpdates->roundChanged($roundId);
            // Solved in advance: their results came in with the publishing (venue-parts.md §7)
            $this->liveUpdates->entriesChanged($roundId, array_values(array_filter(is_array($released) ? $released : [], is_string(...))));

            if ($picturesComeOut) {
                $this->liveUpdates->puzzlesRevealed($roundId);
            }
        } else {
            $this->messageBus->dispatch(new UnpublishRoundResults($competitionId, $roundId));
            $this->liveUpdates->roundChanged($roundId);
        }

        return new JsonResponse($this->roundResultsJson->of($roundId));
    }
}
