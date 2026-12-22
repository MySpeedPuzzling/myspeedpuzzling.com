<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\PuzzleBoxCard;
use SpeedPuzzling\Web\Results\PuzzleBoxEditor;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One card: the box as prepared from its puzzles, and the three answers. Answered, the next card comes - or the review the
 * moderator came from (`?return=`). `?merge_request=`: the report that these puzzles are one is closed with the answer.
 */
final class PuzzleBoxCardController extends AbstractController
{
    private const string ONE_BOX = 'one_box';
    private const string SEPARATE = 'separate';
    private const string SAME = 'same';

    public function __construct(
        private readonly GetPuzzleBoxSuggestions $getPuzzleBoxSuggestions,
        private readonly GetPuzzleBoxForEditing $getPuzzleBoxForEditing,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes/{suggestionId}', name: 'admin_puzzle_box_card', methods: ['GET', 'POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $suggestionId): Response
    {
        $moderatorId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;
        $card = $this->getPuzzleBoxSuggestions->byId($suggestionId) ?? throw new PuzzleBoxSuggestionNotFound();
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('puzzle-box-card', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            try {
                return $this->answer($request, $card, $moderatorId);
            } catch (InvalidPuzzleBox $exception) {
                $error = $exception->getMessage();
            } catch (PuzzleNotFound) {
                $error = 'One of the puzzles no longer exists - look again.';
            } catch (PuzzleBoxNotFound) {
                $error = 'The box was undone meanwhile - look again.';
            } catch (PuzzleIsStillSecret) {
                $error = 'A competition keeps one of the puzzles secret - it waits for the reveal.';
            } catch (PuzzleBoxSuggestionAlreadyDecided) {
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::PuzzleBox, $card->id, $moderatorId, false));

                return $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
            } catch (ModerationItemWithTheTeam $exception) {
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
            }
        }

        $editor = $this->getPuzzleBoxForEditing->draft($card->puzzleIds);

        if ($error !== null) {
            $submitted = SubmittedPuzzleBox::fromRequest($request);
            $editor = $this->getPuzzleBoxForEditing->resubmitted($editor, $submitted->name, $submitted->puzzlesCount, $submitted->places);
        }

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $escalation = $card->isPending() ? $this->getModerationEscalations->latestOf(EscalationSubject::PuzzleBox, $card->id) : null;

        return $this->render('admin/puzzle_box_card.html.twig', [
            'card' => $card,
            'editor' => $editor,
            'error' => $error,
            'escalation' => $escalation,
            'locked' => $escalation?->isOpen() === true && $isAdmin === false,
            'can_escalate' => $card->isPending() && $isAdmin === false && $escalation?->isOpen() !== true,
            'present_moderators' => $card->isPending() ? $this->getModerationPresence->othersOn(EscalationSubject::PuzzleBox, $card->id, $moderatorId) : [],
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * @throws InvalidPuzzleBox
     * @throws PuzzleNotFound
     * @throws PuzzleBoxNotFound
     * @throws PuzzleIsStillSecret
     * @throws PuzzleBoxSuggestionAlreadyDecided
     * @throws ModerationItemWithTheTeam
     */
    private function answer(Request $request, PuzzleBoxCard $card, string $moderatorId): Response
    {
        $submitted = SubmittedPuzzleBox::fromRequest($request);

        switch ($request->request->getString('answer')) {
            case self::ONE_BOX:
                $boxId = $request->request->getString('box');
                $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
                    suggestionId: $card->id,
                    moderatorId: $moderatorId,
                    name: $submitted->name,
                    places: $submitted->places,
                    puzzlesCount: $submitted->puzzlesCount,
                    newBoxId: Uuid::uuid7(),
                    existingBoxId: $boxId !== '' ? $boxId : null,
                ));
                $this->closeMergeRequest($request, $moderatorId, sprintf('These are different puzzles that come in one box, "%s". They are linked now - thank you for noticing!', $submitted->name));
                $this->addFlash('success', sprintf('"%s" is one box now.', $submitted->name));
                break;

            case self::SEPARATE:
                $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate($card->id, $moderatorId, Uuid::uuid7()));
                $this->closeMergeRequest($request, $moderatorId, 'These are different puzzles, each in a box of its own - the brand printed the same barcode on them.');
                $this->addFlash('success', 'Separate boxes - nobody is asked about these puzzles again.');
                break;

            case self::SAME:
                $puzzleIds = SubmittedPuzzleBox::puzzleIds($request);

                if (count($card->puzzleIds) > 2 && array_diff($card->puzzleIds, $puzzleIds) === []) {
                    throw new InvalidPuzzleBox('Leave only the pictures ticked that are the same puzzle, then answer again.');
                }

                $mergeRequestId = Uuid::uuid7()->toString();
                $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card->id, $moderatorId, $puzzleIds, $mergeRequestId));

                return $this->redirectToRoute('admin_puzzle_merge_request_detail', [
                    'id' => $mergeRequestId,
                    'return' => $this->generateUrl('admin_puzzle_boxes'),
                    'return_title' => 'Boxes',
                ], Response::HTTP_SEE_OTHER);

            default:
                throw new InvalidPuzzleBox('Pick an answer.');
        }

        $return = ReturnUrl::tryFrom($request->query->getString('return'));

        if ($return !== null) {
            return $this->redirect((string) $return, Response::HTTP_SEE_OTHER);
        }

        $next = $this->nextCardId();

        return $next !== null
            ? $this->redirectToRoute('admin_puzzle_box_card', ['suggestionId' => $next], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
    }

    private function closeMergeRequest(Request $request, string $moderatorId, string $reason): void
    {
        $mergeRequestId = $request->query->getString('merge_request');

        if (Uuid::isValid($mergeRequestId) === false) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RejectPuzzleMergeRequest($mergeRequestId, $moderatorId, $reason));
        } catch (PuzzleMergeRequestAlreadyReviewed | ModerationItemWithTheTeam $exception) {
            // The box is saved either way
            $this->addFlash('warning', 'The merge request stayed as it is: ' . lcfirst($exception->getMessage()));
        }
    }

    private function nextCardId(): null|string
    {
        $cards = $this->getPuzzleBoxSuggestions->pending();
        $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::PuzzleBox, array_map(static fn (PuzzleBoxCard $card): string => $card->id, $cards));

        return array_find($cards, static fn (PuzzleBoxCard $card): bool => ($escalations[$card->id] ?? null)?->isOpen() !== true)?->id;
    }
}
