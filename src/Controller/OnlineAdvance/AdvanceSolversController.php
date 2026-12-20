<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\ChooseAdvanceSolvers;
use SpeedPuzzling\Web\Results\AdvanceSolversChosen;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The ticks "may solve in advance" at the personal links of the event's Online timing page (venue-parts.md §7) - only the
 * people the form showed are changed, so a host with an older page takes nobody away.
 */
final class AdvanceSolversController extends AbstractController
{
    public function __construct(
        private readonly AdvanceHostActions $actions,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/lide',
            'en' => '/en/online-rounds/{roundId}/advance/people',
            'es' => '/es/online-rounds/{roundId}/advance/people',
            'ja' => '/ja/online-rounds/{roundId}/advance/people',
            'fr' => '/fr/online-rounds/{roundId}/advance/people',
            'de' => '/de/online-rounds/{roundId}/advance/people',
        ],
        name: 'online_advance_solvers',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        [$onlineRound, $playerId] = $this->actions->admit($request, $roundId);
        $roundId = $onlineRound->round->id->toString();
        $competitionId = $onlineRound->round->competition->id->toString();

        if ($playerId !== null) {
            $chosen = $this->messageBus->dispatch(new ChooseAdvanceSolvers(
                competitionId: $competitionId,
                roundId: $roundId,
                actingPlayerId: $playerId,
                shownParticipantIds: self::ids($request, 'shown'),
                chosenParticipantIds: self::ids($request, 'chosen'),
            ))->last(HandledStamp::class)?->getResult();
            assert($chosen instanceof AdvanceSolversChosen);

            $this->actions->say('success', 'people', ['%count%' => $chosen->count, '%round%' => $onlineRound->round->name], 'advance-people-' . $roundId);

            if ($chosen->nobodyNew) {
                $this->actions->refused(new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_RECORDING));
            }
        }

        return $this->redirect($this->generateUrl('online_links', ['competitionId' => $competitionId]) . '#advance-people-' . $roundId, Response::HTTP_SEE_OTHER);
    }

    /**
     * @return list<string>
     */
    private static function ids(Request $request, string $field): array
    {
        return array_values(array_filter($request->request->all($field), static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id)));
    }
}
