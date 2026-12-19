<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Message\SendOnlineReply;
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
 * "Reply" on a puzzler's message to the hosts (docs/features/online-competitions/venue-parts.md §4 "Moderation",
 * block 1 - in the control room and on the moderation page alike): `text` (≤ 300) to that person only (SendOnlineReply);
 * their phone reads it with the round's messages on the `online.message` signal. A message of another round is a 404.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineMessageReplyController extends AbstractController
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
            'cs' => '/online-kola/{roundId}/zpravy/{messageId}/odpovedet',
            'en' => '/en/online-rounds/{roundId}/messages/{messageId}/reply',
            'es' => '/es/online-rounds/{roundId}/messages/{messageId}/reply',
            'ja' => '/ja/online-rounds/{roundId}/messages/{messageId}/reply',
            'fr' => '/fr/online-rounds/{roundId}/messages/{messageId}/reply',
            'de' => '/de/online-rounds/{roundId}/messages/{messageId}/reply',
        ],
        name: 'online_round_message_reply',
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

        $replyId = $request->request->getString('reply_id');

        try {
            // A message of another round: OnlineMessageNotFound, a 404
            $this->messageBus->dispatch(new SendOnlineReply(
                messageId: Uuid::isValid($replyId) ? strtolower($replyId) : Uuid::uuid7()->toString(),
                roundId: $roundId,
                repliedToMessageId: $messageId,
                text: $request->request->getString('text'),
                hostPlayerId: $profile->playerId,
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

        return $this->answerTheHostOnMessages($request, $roundId, 'success', $this->translator->trans('online_rounds.messages.flash.replied'));
    }
}
