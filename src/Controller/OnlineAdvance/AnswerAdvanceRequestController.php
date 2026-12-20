<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host answers a name typed at the private address (venue-parts.md §7): who it is, somebody new, or no.
 */
final class AnswerAdvanceRequestController extends AbstractController
{
    public const string NEW_PERSON = 'new';

    public function __construct(
        private readonly AdvanceHostActions $actions,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/zadosti/{requestId}',
            'en' => '/en/online-rounds/{roundId}/advance/requests/{requestId}',
            'es' => '/es/online-rounds/{roundId}/advance/requests/{requestId}',
            'ja' => '/ja/online-rounds/{roundId}/advance/requests/{requestId}',
            'fr' => '/fr/online-rounds/{roundId}/advance/requests/{requestId}',
            'de' => '/de/online-rounds/{roundId}/advance/requests/{requestId}',
        ],
        name: 'online_advance_answer',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'requestId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId, string $requestId): Response
    {
        [$onlineRound, $playerId] = $this->actions->admit($request, $roundId);
        $round = $onlineRound->round;
        $person = $request->request->getString('person');
        $accept = $request->request->getString('answer') === 'yes';

        if ($playerId !== null) {
            if ($accept && $person !== self::NEW_PERSON && Uuid::isValid($person) === false) {
                $this->actions->say('warning', 'choose_person', landing: 'advance-requests');
            } else {
                try {
                    $this->messageBus->dispatch(new AnswerAdvanceRequest(
                        competitionId: $round->competition->id->toString(),
                        roundId: $round->id->toString(),
                        requestId: $requestId,
                        actingPlayerId: $playerId,
                        accept: $accept,
                        participantId: $accept && $person !== self::NEW_PERSON ? $person : null,
                    ));
                    $this->actions->say('success', $accept ? 'request_yes' : 'request_no', landing: 'advance-requests');
                } catch (OnlineAdvanceRefused $refused) {
                    $this->actions->refused($refused);
                }
            }
        }

        return $this->redirectToRoute('online_advance_runs', ['roundId' => $round->id->toString()], Response::HTTP_SEE_OTHER);
    }
}
