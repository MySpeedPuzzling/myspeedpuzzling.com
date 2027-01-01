<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\SuspiciousTimes;

use SpeedPuzzling\Web\Entity\SuspiciousTimeCase;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadyMarkedSuspicious;
use SpeedPuzzling\Web\Exceptions\SuspiciousTimeCaseChanged;
use SpeedPuzzling\Web\FormData\MarkResultTimeFormData;
use SpeedPuzzling\Web\FormType\MarkResultTimeFormType;
use SpeedPuzzling\Web\Message\MarkSolvingTimeSuspiciousDirectly;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeCaseDetail;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeEvidence;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Security\SuspiciousResultsVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspicionFingerprint;
use SpeedPuzzling\Web\Value\SuspiciousTimeReason;
use SpeedPuzzling\Web\Value\TimeVerificationPrivacy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Needs verification" opened from a result's own window (docs/features/suspicious-time-review.md, "On the result
 * itself") - for a time the scan did not raise, or has not yet. In the window it ends on the result again, which then
 * carries the label.
 */
#[IsGranted(SuspiciousResultsVoter::REVIEW_SUSPICIOUS_TIMES)]
final class MarkResultTimeController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleResultDetail $getPuzzleResultDetail,
        private readonly GetSuspiciousTimeCaseDetail $getSuspiciousTimeCaseDetail,
        private readonly GetSuspiciousTimeEvidence $getSuspiciousTimeEvidence,
        private readonly PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private readonly SuspiciousTimeCaseRepository $suspiciousTimeCaseRepository,
        private readonly PlayerRepository $playerRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/admin/time-verification/result/{timeId}',
        name: 'admin_time_verification_mark_result',
        requirements: ['timeId' => TimeVerificationController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        // Only a result there is a window for (not a private player's, not a relay) - 404. The moderator's own block does not
        // count here, as in the whole admin area (HiddenPlayers)
        $result = $this->getPuzzleResultDetail->byTimeId($timeId, $profile->playerId);
        $time = $this->puzzleSolvingTimeRepository->get($timeId);
        TimeVerificationPrivacy::assertShownTo($this->playerRepository->get($profile->playerId), $time);

        // Nothing to verify on a relax or unfinished result
        if ($time->secondsToSolve === null) {
            throw new PuzzleSolvingTimeNotFound();
        }

        $backToResult = $this->redirectToRoute('puzzle_result_detail', ['timeId' => $timeId], Response::HTTP_SEE_OTHER);

        if ($time->suspicious) {
            return $backToResult;
        }

        $fingerprint = SuspicionFingerprint::ofTime($time);
        $data = new MarkResultTimeFormData();
        $data->fingerprint = $fingerprint;
        $form = $this->createForm(MarkResultTimeFormType::class, $data);
        $form->handleRequest($request);
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        if ($form->isSubmitted() && $form->isValid()) {
            $error = $this->mark($timeId, $profile->playerId, $data);

            if ($error === null) {
                // In the window the result says it itself - a flash would wait for the next page
                if ($inModal === false) {
                    $this->addFlash('success', 'Marked as needing verification. The time no longer counts. The player sees a notice about it within 12 hours.');
                }

                return $backToResult;
            }

            $form->addError(new FormError($error));
        }

        $case = $this->suspiciousTimeCaseRepository->findByTime($timeId);

        return $this->render($inModal ? 'admin/suspicious_times/_mark_result_modal.html.twig' : 'admin/suspicious_times/mark_result.html.twig', [
            'mark_form' => $form,
            'result' => $result,
            'members' => $this->getSuspiciousTimeCaseDetail->membersOf($timeId, $profile->isAdmin),
            'time' => $time,
            'case' => $case,
            // The reasons of a case the scan raised about this very entry go to the player with the mark
            'reasons_shown' => $case !== null && $case->isPending() && $case->fingerprint === $fingerprint
                ? $this->reasonsShown($case)
                : [],
        ]);
    }

    /**
     * As on the queue's card: without a puzzle that became secret after the reason was found
     *
     * @return list<SuspiciousTimeReason>
     */
    private function reasonsShown(SuspiciousTimeCase $case): array
    {
        $reasons = $this->getSuspiciousTimeEvidence->withoutUnnameable(['shown' => $case->reasons()])['shown'] ?? [];

        return array_values(array_filter($reasons, static fn (SuspiciousTimeReason $reason): bool => $reason->code->isShownToPlayer()));
    }

    /**
     * @return null|string why nothing was saved
     */
    private function mark(string $timeId, string $moderatorId, MarkResultTimeFormData $data): null|string
    {
        $note = trim($data->note ?? '');

        try {
            $this->messageBus->dispatch(new MarkSolvingTimeSuspiciousDirectly(
                timeId: strtolower($timeId),
                decidedById: $moderatorId,
                note: $note === '' ? null : $note,
                reasonCodes: null,
                toldByHand: false,
                viaInternalApi: false,
                seenFingerprint: $data->fingerprint ?? '',
            ));
        } catch (SolvingTimeAlreadyMarkedSuspicious) {
            // Somebody was faster - the result says it
            return null;
        } catch (ModerationItemWithTheTeam $exception) {
            return $exception->getMessage();
        } catch (HandlerFailedException $exception) {
            if ($exception->getPrevious() instanceof SuspiciousTimeCaseChanged) {
                return 'This result changed meanwhile - nothing was saved. Open it again and have another look.';
            }

            throw $exception;
        }

        return null;
    }
}
