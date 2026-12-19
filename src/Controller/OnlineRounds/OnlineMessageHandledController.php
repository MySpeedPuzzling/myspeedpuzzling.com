<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MarkOnlineMessageHandled;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Handled" on a puzzler's message to the hosts (docs/features/online-competitions/venue-parts.md §2): the message is
 * done for every host - their lists get the signal once committed. A message of another round is a 404.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineMessageHandledController extends AbstractController
{
    use AnswersTheHostOnMessages;

    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineMessageSignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/zpravy/{messageId}/vyrizeno',
            'en' => '/en/online-rounds/{roundId}/messages/{messageId}/handled',
            'es' => '/es/online-rounds/{roundId}/messages/{messageId}/handled',
            'ja' => '/ja/online-rounds/{roundId}/messages/{messageId}/handled',
            'fr' => '/fr/online-rounds/{roundId}/messages/{messageId}/handled',
            'de' => '/de/online-rounds/{roundId}/messages/{messageId}/handled',
        ],
        name: 'online_round_message_handled',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'messageId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId, string $messageId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $roundId = $round->id->toString();
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::MESSAGES_CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->answerTheHostOnMessages($request, $roundId, 'warning', $this->translator->trans('online_rounds.messages.flash.expired'));
        }

        // A message of another round, or gone (pruned): OnlineMessageNotFound, a 404
        $this->messageBus->dispatch(new MarkOnlineMessageHandled($roundId, $messageId, $profile->playerId));
        $this->signal->toHosts($roundId);

        return $this->answerTheHostOnMessages($request, $roundId, 'success', $this->translator->trans('online_rounds.messages.flash.handled'));
    }
}
