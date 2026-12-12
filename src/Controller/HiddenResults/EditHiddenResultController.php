<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HiddenResults;

use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\FormData\EditHiddenResultFormData;
use SpeedPuzzling\Web\FormType\EditHiddenResultFormType;
use SpeedPuzzling\Web\Message\EditHiddenResult;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReturn;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\SolvingTime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Edit" of a waiting hidden result (docs/features/hidden-results.md §17) - its tracker only (anybody else, a
 * co-puzzler included, gets 404). A plain page in every shell (web, iOS, Android), opened from "Hidden for now" and
 * from "My attempts" on the puzzle page; a refusal re-renders it with 422 and everything typed, a save goes back to the
 * block with 303.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditHiddenResultController extends AbstractController
{
    public function __construct(
        readonly private HiddenResultRepository $hiddenResultRepository,
        readonly private GetHiddenResults $getHiddenResults,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private HiddenResultReturn $hiddenResultReturn,
    ) {
    }

    #[Route(
        path: '/{_locale}/hidden-results/{hiddenResultId}/edit',
        name: 'hidden_result_edit',
        requirements: ['hiddenResultId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $hiddenResultId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        // Somebody else's (or none) = 404, never "not yours"; a stored form this code can not read can not be edited
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($hiddenResultId, $profile->playerId);
        $payload = $hiddenResult->readablePayload() ?? throw new HiddenResultNotFound();

        // The row as the block shows it (the badge, a puzzle kept secret now)
        $row = null;

        foreach ($this->getHiddenResults->forPlayer($profile->playerId) as $candidate) {
            if ($candidate->isTracker && $candidate->id === $hiddenResult->id->toString()) {
                $row = $candidate;
            }
        }

        if ($row === null) {
            throw new HiddenResultNotFound();
        }

        $form = $this->createForm(EditHiddenResultFormType::class, EditHiddenResultFormData::fromPayload($payload), [
            'kind' => $payload->kind,
            'action' => $this->generateUrl('hidden_result_edit', ['hiddenResultId' => $row->id, 'return' => $this->hiddenResultReturn->of($request)]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new EditHiddenResult(
                    hiddenResultId: $row->id,
                    playerId: $profile->playerId,
                    time: $data->timeAsString(),
                    piecesPlaced: $payload->kind === HiddenResultKind::Unfinished ? $data->piecesPlacedCount() : null,
                    finishedAt: $data->finishedAt,
                    comment: $data->comment,
                    firstAttempt: $data->firstAttempt,
                    unboxed: $data->unboxed,
                ));

                $this->addFlash('success', $this->translator->trans('hidden_results.flash.edited'));

                return $this->hiddenResultReturn->redirect($request);
            } catch (HandlerFailedException $exception) {
                $this->refused($exception->getPrevious() ?? $exception, $form, $payload->kind);
            }
        }

        return $this->render('hidden_results/edit.html.twig', [
            'row' => $row,
            'kind' => $payload->kind,
            'form' => $form,
            'back_url' => $this->hiddenResultReturn->back($request),
            'return_url' => $this->hiddenResultReturn->of($request),
        ], new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * A refusal of the handler as an error on its field - the save's own words where it has them.
     *
     * @param FormInterface<EditHiddenResultFormData> $form
     */
    private function refused(\Throwable $refusal, FormInterface $form, HiddenResultKind $kind): void
    {
        if ($refusal instanceof HiddenResultNotFound) {
            throw $refusal;
        }

        $error = match (true) {
            $refusal instanceof FirstTryAlreadyTaken => ['firstAttempt', $this->translator->trans('hidden_results.edit.error.first_try_taken')],
            $refusal instanceof HiddenResultRefused => ['firstAttempt', $this->translator->trans('hidden_results.form.error.' . $refusal->reason)],
            $refusal instanceof SuspiciousPpm => ['timeMinutes', $this->translator->trans('hidden_results.form.error.too_fast')],
            $refusal instanceof InvalidPiecesPlaced && $kind === HiddenResultKind::Unfinished => ['piecesPlaced', $refusal->allPlaced()
                ? $this->translator->trans('unfinished_result.form.pieces_all', ['%count%' => $refusal->puzzlePiecesCount])
                : $this->translator->trans('unfinished_result.form.pieces_invalid', ['%max%' => max(1, $refusal->puzzlePiecesCount - 1)])],
            $refusal instanceof UnfinishedTotalTimeWithinLimit && $kind === HiddenResultKind::Unfinished => ['timeMinutes', $this->translator->trans('unfinished_result.form.total_within_limit', [
                '%minutes%' => $refusal->minutesLimit,
                '%time%' => (new SolvingTime($refusal->totalSeconds))->toTimeString() ?? '',
            ])],
            $refusal instanceof PuzzleNotRevealedYet, $refusal instanceof PuzzleNotFound => [null, $this->translator->trans('hidden_results.edit.error.secret_puzzle')],
            // The rest of the save's final refusals (the people, the event's round) - nothing this page can change
            $refusal instanceof CanNotAssembleEmptyGroup,
            $refusal instanceof PlayerNotFound,
            $refusal instanceof CompetitionRoundNotFound,
            $refusal instanceof InvalidPiecesPlaced,
            $refusal instanceof UnfinishedTotalTimeWithinLimit,
            $refusal instanceof UnfinishedResultNeedsTimeLimit => [null, $this->translator->trans('hidden_results.edit.error.refused')],
            // Anything else is no refusal but a failure - not dressed up as one
            default => throw $refusal,
        };

        [$field, $message] = $error;

        if ($field !== null && $form->has($field)) {
            $form->get($field)->addError(new FormError($message));
        } else {
            $form->addError(new FormError($message));
        }
    }
}
