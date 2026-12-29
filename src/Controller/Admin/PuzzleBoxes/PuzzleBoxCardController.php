<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\PuzzleBoxCard;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BoxNamesForm;
use SpeedPuzzling\Web\Services\PuzzleBoxes\SubmittedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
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
        private readonly SubmittedBoxPicture $submittedBoxPicture,
        private readonly BoxNamesForm $boxNamesForm,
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
            } catch (PuzzleBoxChangedMeanwhile $exception) {
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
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

        try {
            $editor = $this->getPuzzleBoxForEditing->draft($card->puzzleIds);
        } catch (PuzzleIsStillSecret) {
            $this->addFlash('warning', 'A competition keeps a puzzle of that box secret - it waits for the reveal.');

            return $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
        }

        $namesForm = $error !== null ? $this->boxNamesForm->sent($request) : $this->boxNamesForm->of($editor);

        if ($error !== null) {
            $submitted = SubmittedPuzzleBox::fromRequest($request);
            $editor = $this->getPuzzleBoxForEditing->resubmitted($editor, $editor->name, $submitted->puzzlesCount, $submitted->places);
        }

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $escalation = $card->isPending() ? $this->getModerationEscalations->latestOf(EscalationSubject::PuzzleBox, $card->id) : null;

        return $this->render('admin/puzzle_box_card.html.twig', [
            'card' => $card,
            'editor' => $editor,
            'names' => $namesForm->createView(),
            'error' => $error,
            // Asked once whether really all of more than two pictures are one puzzle - the same answer again says yes
            'confirm_all_same' => $error !== null && $request->request->getString('answer') === self::SAME && array_diff($card->puzzleIds, SubmittedPuzzleBox::puzzleIds($request)) === [],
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
     * @throws PuzzleBoxChangedMeanwhile
     * @throws PuzzleIsStillSecret
     * @throws PuzzleBoxSuggestionAlreadyDecided
     * @throws ModerationItemWithTheTeam
     */
    private function answer(Request $request, PuzzleBoxCard $card, string $moderatorId): Response
    {
        $submitted = SubmittedPuzzleBox::fromRequest($request);
        $mergeRequestId = $request->query->getString('merge_request') ?: null;

        switch ($request->request->getString('answer')) {
            case self::ONE_BOX:
                $namesForm = $this->boxNamesForm->sent($request);

                if ($namesForm->isValid() === false) {
                    throw new InvalidPuzzleBox('The box is not saved: check its names.');
                }

                $names = $namesForm->getData();
                $boxId = $request->request->getString('box');
                $newBoxId = Uuid::uuid7();
                $closed = $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
                    suggestionId: $card->id,
                    moderatorId: $moderatorId,
                    name: $names->mainTitle(),
                    places: $submitted->places,
                    puzzlesCount: $submitted->puzzlesCount,
                    newBoxId: $newBoxId,
                    shownPuzzleIds: SubmittedPuzzleBox::shownPuzzleIds($request),
                    existingBoxId: $boxId !== '' ? strtolower($boxId) : null,
                    mergeRequestId: $mergeRequestId,
                    alternativeNames: $names->toPuzzleNames(),
                    nameLanguage: $names->nameLanguage,
                ))->last(HandledStamp::class)?->getResult();
                $this->addFlash('success', sprintf('"%s" is one box now.', $names->mainTitle()));
                $problem = $this->submittedBoxPicture->save($request, $boxId !== '' ? strtolower($boxId) : $newBoxId->toString(), $moderatorId);

                if ($problem !== null) {
                    $this->addFlash('warning', $problem);
                }

                break;

            case self::SEPARATE:
                $closed = $this->messageBus->dispatch(new AnswerPuzzleBoxesSeparate(
                    suggestionId: $card->id,
                    moderatorId: $moderatorId,
                    separationId: Uuid::uuid7(),
                    shownPuzzleIds: SubmittedPuzzleBox::shownPuzzleIds($request),
                    mergeRequestId: $mergeRequestId,
                ))->last(HandledStamp::class)?->getResult();
                $this->addFlash('success', 'Separate boxes - nobody is asked about these puzzles again.');
                break;

            case self::SAME:
                $puzzleIds = SubmittedPuzzleBox::puzzleIds($request);

                if (count($card->puzzleIds) > 2 && array_diff($card->puzzleIds, $puzzleIds) === [] && $request->request->has('all_same') === false) {
                    throw new InvalidPuzzleBox(sprintf('Are all %d pictures one puzzle? Then answer again - or leave only the same ones ticked.', count($puzzleIds)));
                }

                $reviewId = $this->messageBus->dispatch(new AnswerPuzzlesAreTheSame($card->id, $moderatorId, $puzzleIds, Uuid::uuid7()->toString()))->last(HandledStamp::class)?->getResult();

                return $this->redirectToRoute('admin_puzzle_merge_request_detail', [
                    'id' => $reviewId,
                    'return' => $this->generateUrl('admin_puzzle_boxes'),
                    'return_title' => 'Boxes',
                ], Response::HTTP_SEE_OTHER);

            default:
                throw new InvalidPuzzleBox('Pick an answer.');
        }

        if ($mergeRequestId !== null && $closed !== true) {
            $this->addFlash('warning', 'The merge request still waits: it is about other puzzles too, or with the team.');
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

    private function nextCardId(): null|string
    {
        $cards = $this->getPuzzleBoxSuggestions->pending();
        $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::PuzzleBox, array_map(static fn (PuzzleBoxCard $card): string => $card->id, $cards));

        return array_find($cards, static fn (PuzzleBoxCard $card): bool => ($escalations[$card->id] ?? null)?->isOpen() !== true)?->id;
    }
}
