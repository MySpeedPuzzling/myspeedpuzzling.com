<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Message\EditPuzzleQaEntry;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFormRenderer;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use SpeedPuzzling\Web\Value\PuzzleQaText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The author changes their question (until its first answer), answer (15 minutes) or tip (any time) - the same form as
 * asking, in the site modal on the web and a native modal in the apps (docs/features/home-feed/phase-5-puzzle-qa.md
 * "Edits, deletes, retention"). Anything that is not the viewer's live entry answers 404.
 */
final class EditPuzzleQaEntryController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPuzzleQaWriteContext $context,
        readonly private PuzzleQaFormRenderer $form,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $puzzleQaEditPerPlayerLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-qa/{entryId}/edit',
        name: 'puzzle_qa_edit',
        requirements: ['entryId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $entryId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $entry = $this->puzzleQaEntryRepository->get($entryId);
        $puzzleId = $entry->puzzle->id->toString();

        if ($entry->isWrittenBy($viewer->playerId) === false || $entry->isDeleted() || $this->context->puzzleOpen($puzzleId) === false) {
            throw new PuzzleQaNotWritable();
        }

        try {
            $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        } catch (PuzzleNotFound) {
            throw new PuzzleQaNotWritable();
        }

        $kind = $entry->kind;
        $typed = $request->isMethod('GET') ? $entry->content : $request->request->getString('text');
        $language = $kind === PuzzleQaKind::Answer
            ? $entry->language
            : (PuzzleQaLanguage::tryFrom($request->request->getString('language'), $viewer->country) ?? $entry->language);
        $action = $this->generateUrl('puzzle_qa_edit', ['entryId' => $entry->id->toString()]);
        $render = fn (null|string $error, int $status): Response => $this->form->render(
            $request,
            $kind,
            $puzzle,
            $action,
            $typed,
            $language,
            $viewer->country,
            $viewer->isPrivate,
            $error,
            $status,
            isEdit: true,
        );

        if ($request->isMethod('GET')) {
            return $render(null, Response::HTTP_OK);
        }

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token')) === false) {
            return $render('puzzle_qa.error.failed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (PuzzleQaText::tryFrom($typed, $kind) === null) {
            return $render(PuzzleQaText::isTooLong($typed, $kind) ? 'puzzle_qa.error.too_long' : 'puzzle_qa.error.empty', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->puzzleQaEditPerPlayerLimiter->create(strtolower($viewer->playerId))->consume()->isAccepted() === false) {
            $this->logger->info('Puzzle Q&A edit rate limit reached', ['player_id' => $viewer->playerId]);

            return $render('puzzle_qa.error.too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $this->messageBus->dispatch(new EditPuzzleQaEntry($entry->id->toString(), $viewer->playerId, $typed, $kind === PuzzleQaKind::Answer ? null : $language));
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();

            if ($refused instanceof PuzzleQaRefused) {
                return $render($refused->messageKey, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            throw $failed;
        }

        $questionId = match ($kind) {
            PuzzleQaKind::Question => $entry->id->toString(),
            PuzzleQaKind::Answer => $entry->question?->id->toString(),
            PuzzleQaKind::Tip => null,
        };

        return $this->responder->changed($request, $puzzleId, $questionId, 'puzzle_qa.toast.saved', fromForm: true, tipId: $entry->id->toString());
    }
}
