<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeSaysNothingNew;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeWaitsAlready;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingPuzzleBoxChanges;
use SpeedPuzzling\Web\FormData\PuzzleNamesFormData;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BoxNamesForm;
use SpeedPuzzling\Web\Services\PuzzleBoxes\WaitingBoxChanges;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Suggest a change" of a box of several puzzles (docs/features/multi-box/README.md "part 8"). The window knows only what the
 * box's page shows (GetPuzzleBoxes) and never fills in the number: the stored one could tell of a hidden puzzle.
 */
final class SuggestBoxChangeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'suggest-box-change';

    public function __construct(
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly WaitingBoxChanges $waitingBoxChanges,
        private readonly BoxNamesForm $boxNamesForm,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/krabice/{boxId}/navrhnout-zmenu',
            'en' => '/en/box/{boxId}/suggest-change',
            'es' => '/es/caja/{boxId}/sugerir-cambio',
            'ja' => '/ja/box/{boxId}/suggest-change',
            'fr' => '/fr/boite/{boxId}/suggerer-modification',
            'de' => '/de/schachtel/{boxId}/aenderung-vorschlagen',
        ],
        name: 'puzzle_box_suggest_change',
        requirements: ['boxId' => Requirement::UUID],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $boxId): Response
    {
        $box = $this->getPuzzleBoxes->byId($boxId) ?? throw $this->createNotFoundException();
        $playerId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;
        $names = new PuzzleBoxNames($box->name, $box->nameLanguage, $box->alternativeNames);
        $version = hash('xxh128', serialize([$names->name, $names->language, $names->others->toArray()]));
        $namesForm = $this->boxNamesForm->ofNames($names);
        $picked = [];
        $problem = null;
        $countProblem = null;
        $answer = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $namesForm = $this->boxNamesForm->sent($request);
            $picked = SubmittedPuzzleBox::puzzleIds($request);
            $count = trim($request->request->getString('puzzles_count'));

            if ($count !== '' && filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => PuzzleBox::MAX_PUZZLES]]) === false) {
                $countProblem = $this->translator->trans('puzzle_box.suggest.count_wrong', ['%max%' => PuzzleBox::MAX_PUZZLES]);
            }

            if ($request->request->getString('version') !== $version) {
                $problem = $this->translator->trans('puzzle_names.record_changed_meanwhile');
            }

            if ($namesForm->isValid() && $countProblem === null && $problem === null) {
                try {
                    return $this->suggest($request, $box, $playerId, $namesForm, $names);
                } catch (PuzzleBoxChangeWaitsAlready $exception) {
                    // Nothing to correct - what they typed stays
                    $answer = $this->translator->trans('puzzle_report.waiting.already', ['%value%' => $this->waitingBoxChanges->line($exception->waiting)]);
                } catch (PuzzleNotFound | PuzzleIsStillSecret) {
                    $problem = $this->translator->trans('puzzle_box.same_box.not_available');
                } catch (InvalidPuzzleBox) {
                    $problem = $this->translator->trans('puzzle_box.suggest.check');
                } catch (TooManyWaitingPuzzleBoxChanges) {
                    // The window says so instead of the form
                }
            }
        }

        $waiting = $this->waitingBoxChanges->of($boxId, $playerId);
        $inBox = array_map(static fn ($puzzle): string => strtolower($puzzle->puzzleId), [...$box->puzzles, ...$box->wholes]);
        $added = array_values(array_diff($picked, $inBox));
        $hidden = $added !== [] ? $this->secretPuzzleAccess->hiddenFromPlayerAmong($added, $playerId, alsoWhileImageHidden: true) : [];
        $labels = $request->request->all('label');

        $namesView = $namesForm->createView();

        $parameters = [
            'box' => $box,
            'names' => $namesView,
            'wrong_fields' => self::wrongFields($namesView, $countProblem !== null),
            'version' => $version,
            'waiting' => $waiting,
            // Sent and refused: everything stays as it was
            'sent' => $request->isMethod('POST'),
            'picked' => $picked,
            'added' => $this->getPuzzleOverview->byIds(array_values(array_filter($added, static fn (string $id): bool => isset($hidden[$id]) === false))),
            'labels' => array_filter($labels, is_string(...)),
            'puzzles_count' => $request->request->getString('puzzles_count'),
            'max_puzzles' => PuzzleBox::MAX_PUZZLES,
            'problem' => $problem,
            'count_problem' => $countProblem,
            'answer' => $answer,
            'taken_back' => $request->query->has('taken_back') && $request->isMethod('GET') ? $request->query->getBoolean('taken_back') : null,
        ];

        return $this->render(
            $request->headers->get('Turbo-Frame') === 'modal-frame' ? 'puzzle-report/box_change_modal.html.twig' : 'puzzle-report/box_change.html.twig',
            $parameters,
            new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK),
        );
    }

    /**
     * @param FormInterface<PuzzleNamesFormData> $namesForm
     *
     * @throws PuzzleBoxChangeWaitsAlready
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     * @throws InvalidPuzzleBox
     * @throws TooManyWaitingPuzzleBoxChanges
     */
    private function suggest(Request $request, PuzzleBoxView $box, string $playerId, FormInterface $namesForm, PuzzleBoxNames $shownNames): Response
    {
        $submitted = SubmittedPuzzleBox::fromRequest($request);
        $shown = SubmittedPuzzleBox::shownPuzzleIds($request);
        $ticked = array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $submitted->places);
        $names = $namesForm->getData();

        try {
            $waited = $this->messageBus->dispatch(new SubmitPuzzleBoxChangeRequest(
                changeRequestId: Uuid::uuid7(),
                boxId: $box->boxId,
                playerId: $playerId,
                names: new PuzzleBoxNames($names->mainTitle(), $names->nameLanguage, $names->toPuzzleNames()),
                shownNames: $shownNames,
                puzzlesCount: $submitted->puzzlesCount,
                puzzlesToAdd: array_values(array_filter($submitted->places, static fn (PuzzleBoxPlace $place): bool => in_array($place->puzzleId, $shown, true) === false)),
                puzzlesToRemove: array_values(array_diff($shown, $ticked)),
            ))->last(HandledStamp::class)?->getResult();
        } catch (PuzzleBoxChangeSaysNothingNew) {
            return $this->done($request, $box->boxId, $this->translator->trans('puzzle_report.flash.no_changes'), 'warning');
        }

        $message = $this->translator->trans('puzzle_report.flash.changes_submitted');

        if ($waited instanceof PuzzleBoxProposal && $waited->isEmpty() === false) {
            $message .= ' ' . $this->translator->trans('puzzle_report.waiting.rest_filed', ['%fields%' => $this->waitingBoxChanges->line($waited)]);
        }

        return $this->done($request, $box->boxId, $message, 'success');
    }

    /**
     * The line above the button (form/_end.html.twig): the names count themselves, the number is written by hand.
     *
     * @return null|array{count: int, first: string, all_empty: bool}
     */
    private static function wrongFields(FormView $names, bool $wrongCount): null|array
    {
        /** @var null|array{count: int, first: string, all_empty: bool} $wrong */
        $wrong = $names->vars['wrong_fields'] ?? null;

        if ($wrongCount === false) {
            return $wrong;
        }

        return ['count' => ($wrong['count'] ?? 0) + 1, 'first' => $wrong['first'] ?? 'box-change-count', 'all_empty' => false];
    }

    private function done(Request $request, string $boxId, string $message, string $type): Response
    {
        // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
        if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_box_change_sent_stream.html.twig', ['message' => $message, 'type' => $type]);
        }

        $this->addFlash($type, $message);

        return $this->redirectToRoute('puzzle_box', ['boxId' => $boxId], Response::HTTP_SEE_OTHER);
    }
}
