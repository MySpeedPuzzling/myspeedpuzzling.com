<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIdTaken;
use SpeedPuzzling\Web\FormData\AddCataloguePuzzleFormData;
use SpeedPuzzling\Web\FormType\AddCataloguePuzzleFormType;
use SpeedPuzzling\Web\Message\AddApprovedPuzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByExactEan;
use SpeedPuzzling\Web\Query\GetPuzzleApprovals;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Results\PuzzleDuplicateCandidate;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\ManufacturerResolver;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\Ean;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Add puzzle" of admins and moderators (docs/features/puzzle-approvals.md "Adding a puzzle directly"): the puzzle goes
 * to the catalogue and nowhere else - no time, no collection - and is approved at once. The approval queue's "is it
 * already in the catalogue?" is asked here instead: a likely duplicate (the same EAN, or a similar name of the same
 * brand and pieces) is shown once and saved only after "It is a different puzzle" was ticked for the ones shown.
 *
 * `?ean=` (Unknown barcodes), `?brand=` and `?pieces=` ("add another one") fill the form in.
 */
final class AddCataloguePuzzleController extends AbstractController
{
    // The ids of the shown puzzles the moderator says are different ones - the value of one plain checkbox
    private const string DIFFERENT_FROM = 'different_from';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly GetPuzzleApprovals $getPuzzleApprovals,
        private readonly GetPuzzleRecord $getPuzzleRecord,
        private readonly FindPuzzlesByExactEan $findPuzzlesByExactEan,
        private readonly IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private readonly ManufacturerResolver $manufacturerResolver,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/admin/puzzles/add',
        name: 'admin_add_puzzle',
        methods: ['GET', 'POST'],
        priority: 10,
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $form = $this->createForm(AddCataloguePuzzleFormType::class, $this->startingData($request, $player->timezone), [
            'player_id' => $player->playerId,
        ]);

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        $duplicates = [];

        if ($form->isSubmitted()) {
            $data = $form->getData();
            $puzzleId = $data->puzzleId;

            // Sent again (Back, a second tap) - nothing is changed by it, so nobody may think their corrections were saved
            if ($puzzleId !== null && Uuid::isValid($puzzleId) && $this->getPuzzleRecord->byId($puzzleId) !== null) {
                $this->addFlash('warning', 'This form was already saved and its puzzle added. To change the puzzle, use "Edit puzzle".');

                return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId], Response::HTTP_SEE_OTHER);
            }

            $this->checkHideUntil($form);

            if ($form->isValid()) {
                $duplicates = $this->checkDuplicates($form, $request);
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->puzzleId !== null && $data->brand !== null && $data->piecesCount !== null);
            $newBrand = $this->manufacturerResolver->findExisting($data->brand) === null;

            try {
                $this->messageBus->dispatch(new AddApprovedPuzzle(
                    puzzleId: Uuid::fromString($data->puzzleId),
                    reviewerId: $player->playerId,
                    name: $data->names->mainTitle(),
                    brand: $data->brand,
                    piecesCount: $data->piecesCount,
                    eans: $data->eanList(),
                    brandCodes: $data->brandCodeList(),
                    nameLanguage: $data->names->nameLanguage,
                    alternativeNames: $data->names->toPuzzleNames(),
                    artists: ArtistChoices::fromSubmitted($data->artists),
                    source: MergeDecisionSource::AdminUi,
                    note: $data->note,
                    puzzlePhoto: $data->puzzlePhoto,
                    puzzlePhotoBrowserMetadata: $this->formPhotoStash->browserMetadata($request, $restoredPhotos, $player->playerId)['puzzlePhoto'] ?? null,
                    eanAbsent: $data->eanAbsent,
                    hideUntil: $data->hideUntilInstant(),
                    hideMode: $data->hideMode,
                    approveBrand: true,
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);

                return $this->added($request, $data, $newBrand);
            } catch (InvalidPuzzleValues $exception) {
                $form->addError(new FormError($exception->getMessage()));
            } catch (HandlerFailedException $exception) {
                $previous = $exception->getPrevious();

                if ($previous instanceof InvalidPuzzleValues === false && $previous instanceof PuzzleIdTaken === false) {
                    throw $exception;
                }

                $form->addError(new FormError($previous->getMessage()));
            }
        }

        return $this->render('admin/puzzle_add.html.twig', [
            'form' => $form,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
            'duplicates' => $duplicates,
        ]);
    }

    private function startingData(Request $request, null|string $timezone): AddCataloguePuzzleFormData
    {
        $data = new AddCataloguePuzzleFormData();
        $data->puzzleId = Uuid::uuid7()->toString();
        $data->hideTimezone = TimezoneIdentifier::normalize($timezone) ?? 'UTC';

        $ean = Ean::tryFrom($request->query->getString('ean'));
        $data->eans = $ean !== null ? EanList::fromInputs([$ean->digits])->display() : [];

        $brand = $request->query->getString('brand');
        $data->brand = Uuid::isValid($brand) ? $brand : null;

        $pieces = filter_var($request->query->getString('pieces'), FILTER_VALIDATE_INT);
        $data->piecesCount = $pieces !== false && $pieces > 0 ? $pieces : null;

        return $data;
    }

    /**
     * @param FormInterface<AddCataloguePuzzleFormData> $form
     */
    private function checkHideUntil(FormInterface $form): void
    {
        // A zone that is none is refused by its own field
        if ($form->get('hideTimezone')->isValid() === false) {
            return;
        }

        $hideUntil = $form->getData()->hideUntilInstant();

        if ($hideUntil !== null && $hideUntil <= $this->clock->now()) {
            $form->get('hideUntil')->addError(new FormError('This moment has already passed. Pick a later one, or leave it empty.'));
        }
    }

    /**
     * @param FormInterface<AddCataloguePuzzleFormData> $form
     *
     * @return list<PuzzleDuplicateCandidate> what to show - empty when nothing stands in the way
     */
    private function checkDuplicates(FormInterface $form, Request $request): array
    {
        $data = $form->getData();
        assert($data->brand !== null && $data->piecesCount !== null);

        // An id is sent by the picker only - a brand merged away meanwhile is refused, not a 404 that loses the form
        if (Uuid::isValid($data->brand) && $this->brandExists($data->brand) === false) {
            $form->get('brand')->addError(new FormError('This brand no longer exists. Pick another one.'));

            return [];
        }

        // A competition's secret puzzle is never named here, nor may a second record of it be made
        foreach ($data->eanList()->codes() as $code) {
            $ean = Ean::tryFrom($code);

            foreach ($ean !== null ? $this->findPuzzlesByExactEan->ids($ean) : [] as $puzzleId) {
                if ($this->isPuzzleKeptSecret->byId($puzzleId)) {
                    $form->get('eans')->addError(new FormError(sprintf('A puzzle with the EAN %s is already here, but it is not public yet.', $code)));

                    return [];
                }
            }
        }

        $duplicates = array_values(array_filter(
            $this->getPuzzleApprovals->possibleDuplicatesOfNew(
                $data->names->mainTitle(),
                $data->names->toPuzzleNames(),
                $data->piecesCount,
                $data->eanList(),
                $this->manufacturerResolver->findExisting($data->brand)?->id->toString(),
            ),
            static fn (PuzzleDuplicateCandidate $candidate): bool => $candidate->likelihood() !== 'unlikely',
        ));

        $differentFrom = explode(',', $request->request->getString(self::DIFFERENT_FROM));
        $unanswered = array_filter(
            $duplicates,
            static fn (PuzzleDuplicateCandidate $candidate): bool => in_array($candidate->puzzleId, $differentFrom, true) === false,
        );

        if ($unanswered === []) {
            return [];
        }

        $form->addError(new FormError('Not added yet: this puzzle may already be in the catalogue. Check the puzzles below.'));

        return $duplicates;
    }

    private function brandExists(string $brandId): bool
    {
        try {
            $this->manufacturerResolver->findExisting($brandId);

            return true;
        } catch (ManufacturerNotFound) {
            return false;
        }
    }

    private function added(Request $request, AddCataloguePuzzleFormData $data, bool $newBrand): Response
    {
        assert($data->puzzleId !== null && $data->brand !== null);

        $this->addFlash('success', sprintf(
            '"%s" was added to the catalogue%s.%s',
            $data->names->mainTitle(),
            $data->hideUntil !== null
                ? sprintf(', hidden until %s (%s)', $data->hideUntil->format('j M Y H:i'), $data->hideTimezone)
                : '',
            $newBrand ? sprintf(' The new brand "%s" was created.', ManufacturerResolver::cleanName($data->brand)) : '',
        ));

        $return = $request->query->getString('return');

        if ($data->addAnother) {
            return $this->redirectToRoute('admin_add_puzzle', array_filter([
                'brand' => $this->manufacturerResolver->findExisting($data->brand)?->id->toString(),
                'pieces' => $data->piecesCount,
                'return' => $return,
            ]), Response::HTTP_SEE_OTHER);
        }

        $returnUrl = ReturnUrl::tryFrom($return);

        return $returnUrl !== null
            ? $this->redirect($returnUrl->path, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('puzzle_detail', ['puzzleId' => $data->puzzleId], Response::HTTP_SEE_OTHER);
    }
}
