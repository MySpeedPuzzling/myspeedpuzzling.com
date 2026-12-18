<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MarkOnlineMessageRead;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Use this time" on a puzzler's "I'm done - my time is …" (docs/features/online-competitions/venue-parts.md §2): the
 * message is marked read and the host goes - in a tab of its own, the control room and its video stay - to where the
 * time is saved, with the time filled in and **nothing saved**:
 * - the entry has a Finished tap: the review of its participant with the claimed moment on the tap's moment
 *   (`?participant=…&moment=<epoch ms>`, online_review_controller.js) - the host confirms;
 * - no recorded finish: the results desk with the entry's editor open and the time typed in (`?entry=<ref>&time=H:MM:SS`,
 *   results_desk_controller.js) - the host saves.
 * A message without a moment, before the start or without an entry goes back to the control room with a note.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineMessageUseTimeController extends AbstractController
{
    use AnswersTheHostOnMessages;

    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetOnlineHostMessages $getOnlineHostMessages,
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineMessageSignal $signal,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/zpravy/{messageId}/pouzit-cas',
            'en' => '/en/online-rounds/{roundId}/messages/{messageId}/use-time',
            'es' => '/es/online-rounds/{roundId}/messages/{messageId}/use-time',
            'ja' => '/ja/online-rounds/{roundId}/messages/{messageId}/use-time',
            'fr' => '/fr/online-rounds/{roundId}/messages/{messageId}/use-time',
            'de' => '/de/online-rounds/{roundId}/messages/{messageId}/use-time',
        ],
        name: 'online_round_message_use_time',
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

        $message = $this->getOnlineHostMessages->one($roundId, $messageId, RoundClock::fromRound($round, $this->clock->now())->startedAtMs)
            ?? throw $this->createNotFoundException();

        if ($message->canUseTime() === false || $message->seconds === null) {
            return $this->answerTheHostOnMessages($request, $roundId, 'warning', $this->translator->trans('online_rounds.messages.flash.no_time'));
        }

        $this->messageBus->dispatch(new MarkOnlineMessageRead($roundId, $message->id, $profile->playerId));
        $this->signal->toHosts($roundId);

        if ($message->hasFinish) {
            return $this->redirectToRoute('online_review', [
                'roundId' => $roundId,
                'participant' => $message->reviewParticipantId,
                'moment' => $message->claimedMs,
            ], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('results_desk', [
            'roundId' => $roundId,
            'entry' => $message->deskRef,
            'time' => sprintf('%d:%02d:%02d', intdiv($message->seconds, 3600), intdiv($message->seconds % 3600, 60), $message->seconds % 60),
        ], Response::HTTP_SEE_OTHER);
    }
}
