<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Message\SendOnlineHostMessage;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host's message to everybody in the round, from the control room's messages box (docs/features/online-competitions/
 * venue-parts.md §2 "A host's message"): `text` (at most 300 characters; a preset only fills the box), `message_id` the
 * form's own id (a double submit sends one message). Once committed, every phone of the round gets the data-free
 * `online.message` signal and the hosts' lists theirs (OnlineMessageSignal). The page's script gets JSON `{level,
 * message}`, a plain form a 303 back to the control room.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineHostMessageSendController extends AbstractController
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
            'cs' => '/online-kola/{roundId}/zpravy/poslat',
            'en' => '/en/online-rounds/{roundId}/messages/send',
            'es' => '/es/online-rounds/{roundId}/messages/send',
            'ja' => '/ja/online-rounds/{roundId}/messages/send',
            'fr' => '/fr/online-rounds/{roundId}/messages/send',
            'de' => '/de/online-rounds/{roundId}/messages/send',
        ],
        name: 'online_round_message_send',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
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

        $messageId = $request->request->getString('message_id');

        try {
            $this->messageBus->dispatch(new SendOnlineHostMessage(
                messageId: Uuid::isValid($messageId) ? strtolower($messageId) : Uuid::uuid7()->toString(),
                roundId: $roundId,
                hostPlayerId: $profile->playerId,
                text: $request->request->getString('text'),
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineMessageRefused) {
                return $this->answerTheHostOnMessages($request, $roundId, 'warning', $this->translator->trans('online_rounds.messages.flash.' . ($previous->reason === 'too_long' ? 'too_long' : 'empty')));
            }

            throw $failed;
        }

        $this->signal->toEverybody($roundId);
        $this->signal->toHosts($roundId);

        return $this->answerTheHostOnMessages($request, $roundId, 'success', $this->translator->trans('online_rounds.messages.flash.sent'));
    }
}
