<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MyData;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\ChangeCollectionItemCopies;
use SpeedPuzzling\Web\Message\EditCollectionItemComment;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetExportablePuzzleSolveSummary;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetYourCopy;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CustomFieldsForm;
use SpeedPuzzling\Web\Services\CustomFields\OwnValueSuggestions;
use SpeedPuzzling\Web\Services\CustomFields\SubmittedCustomValues;
use SpeedPuzzling\Web\Services\MyData\CustomFieldsOfMyDataRow;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
 * "Your copy" - the owner's sheet of one puzzle of their collections (docs/features/collections/home-collection/
 * README.md "Your copy", docs/features/my-data.md "Editing one row"): the copies, the comment, the owner's own fields
 * for collection puzzles, and - for members, like everywhere else - the collection it is in. One sheet for two places:
 * My data's table and the card of the owner's collection pages (`?context=collection&return=<the page>`).
 *
 * Every write is a message: `EditCollectionItemComment`, `ChangeCollectionItemCopies`, `SetCollectionItemCustomValues`,
 * `MovePuzzlesToCollection` (the item keeps its id, added date, comment, copies and values). Everything is checked
 * before anything is written (a value that can not be stored, copies outside 1-99, a comment too long, a collection
 * that is not the player's or already holds the puzzle = 422, nothing saved); then the comment, the copies, the
 * fields by a step that never throws, the move.
 *
 * Saved in the modal it answers a Turbo Stream: over My data the modal closes and the table refreshes; over a
 * collection page (`context=collection`) the modal closes and only that card's comment and copies are replaced, every
 * notice a toast - never a page refresh (1,754 cards, a client-side filter and sort).
 */
final class MyDataPuzzleRowController extends AbstractController
{
    /** The main collection in the collection select - a custom one is its uuid */
    public const string MAIN_COLLECTION = 'main';

    /** Opened from a card of the owner's collection page - the save answers that card */
    public const string CONTEXT_COLLECTION = 'collection';

    /** The comment's limit (the add-to-collection form's `Length(max: 500)`, the column's length) */
    public const int COMMENT_MAX_LENGTH = 500;

    /** Symfony's message of that constraint (the `validators` domain) */
    private const string COMMENT_TOO_LONG = 'This value is too long. It should have {{ limit }} character or less.|This value is too long. It should have {{ limit }} characters or less.';

    public function __construct(
        readonly private OwnValueSuggestions $ownValueSuggestions,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionItemRepository $collectionItemRepository,
        readonly private CollectionRepository $collectionRepository,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetExportablePuzzleSolveSummary $getExportablePuzzleSolveSummary,
        readonly private GetYourCopy $getYourCopy,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private CustomFieldsOfMyDataRow $customFieldsOfMyDataRow,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-data/puzzle/{itemId}',
        name: 'my_data_puzzle_row',
        requirements: ['_locale' => MyDataController::LOCALES, 'itemId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $itemId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        assert($viewer !== null);

        $item = $this->collectionItemRepository->get($itemId);

        // Somebody else's puzzle is not there at all
        if ($item->player->id->toString() !== $viewer->playerId) {
            throw new CollectionItemNotFound();
        }

        $itemId = $item->id->toString();
        $puzzleId = $item->puzzle->id->toString();
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $sent = $request->isMethod('POST') ? $request->request : $request->query;
        $context = $sent->getString('context') === self::CONTEXT_COLLECTION ? self::CONTEXT_COLLECTION : null;
        $return = ReturnUrl::tryFrom($sent->getString('return'));
        $returnUrl = $return !== null ? (string) $return : $this->defaultReturnUrl($context, $item);
        // The collection page the item is on before a move - only over that page may a move take its card away
        $storedPageUrl = $this->defaultReturnUrl(self::CONTEXT_COLLECTION, $item);

        // Moving between collections is the members' feature it is on the collection pages
        $collections = [];

        if ($viewer->activeMembership) {
            $collections[self::MAIN_COLLECTION] = $this->translator->trans('my_data.main_collection');

            foreach ($this->getPlayerCollections->byPlayerId($viewer->playerId, true) as $collection) {
                if ($collection->collectionId !== null) {
                    $collections[$collection->collectionId] = $collection->name;
                }
            }
        }

        $storedCollection = $item->collection?->id->toString() ?? self::MAIN_COLLECTION;
        $pickedCollection = $storedCollection;
        $storedComment = $item->comment ?? '';
        $comment = $storedComment;
        $storedCopies = $item->copies;
        $copies = $storedCopies;
        $typedCopies = (string) $storedCopies;

        $ownFields = $this->customFieldsOfMyDataRow->onCollectionItemOfSignedInViewer($itemId);
        $inputs = $ownFields->storedInputs();
        $problems = [];
        $collectionError = null;
        $commentError = null;
        $copiesError = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(MyDataResultRowController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $comment = trim($request->request->getString('comment'));
            $commentError = self::commentRefusal($comment, $this->translator);
            $inputs = $ownFields->inputsAfter(SubmittedCustomValues::of($request));
            $problems = $ownFields->problems($inputs);

            // A form without the number (a tab opened before it was there, or a list of puzzles the player does not
            // necessarily have - CollectionType) leaves the copies as they are
            if ($item->countsAsOwned() && $request->request->has('copies')) {
                $typedCopies = trim($request->request->getString('copies'));
                $parsed = self::copiesOf($typedCopies);

                if ($parsed === null) {
                    $copiesError = $this->translator->trans('your_copy.copies.invalid', ['%max%' => CollectionItem::MAX_COPIES]);
                } else {
                    $copies = $parsed;
                }
            }

            if ($collections !== [] && $request->request->has('collection')) {
                $pickedCollection = strtolower($request->request->getString('collection'));
            }

            // Before anything is written: the collection is one of the player's own and does not hold the puzzle yet -
            // two items becoming one would take this item (and the comment just typed) away
            if ($pickedCollection !== $storedCollection) {
                $collectionError = $this->collectionRefusal($pickedCollection, $collections, $item);
            }

            if ($problems === [] && $collectionError === null && $commentError === null && $copiesError === null) {
                $commentChanged = $comment !== trim($storedComment);

                if ($commentChanged) {
                    $this->messageBus->dispatch(new EditCollectionItemComment(
                        collectionItemId: $itemId,
                        playerId: $viewer->playerId,
                        comment: $comment !== '' ? $comment : null,
                    ));
                }

                $copiesChanged = $copies !== $storedCopies;

                if ($copiesChanged) {
                    $this->messageBus->dispatch(new ChangeCollectionItemCopies(
                        collectionItemId: $itemId,
                        playerId: $viewer->playerId,
                        copies: $copies,
                    ));
                }

                // After the comment and the copies: neither can lose them. The fields never throw (CustomFieldsOfMyDataRow)
                $changedFields = $ownFields->changed($inputs);
                $fieldsSaved = $changedFields === [] || $this->customFieldsOfMyDataRow->saveOnCollectionItemOfSignedInViewer($itemId, $changedFields);
                // null = no move asked for; false = it failed; 0 = the handler moved nothing (the puzzle left the
                // collection meanwhile, or the other one holds it by now)
                $moved = $pickedCollection !== $storedCollection ? $this->move($viewer->playerId, $puzzleId, $storedCollection, $pickedCollection) : null;
                $movedAway = $moved !== null && $moved !== false && $moved > 0;

                // "Saved" only for what was saved; every notice is said where the player is
                $notices = $context === self::CONTEXT_COLLECTION
                    ? $this->collectionNotices($commentChanged || $copiesChanged || $changedFields !== [] || $movedAway, $fieldsSaved, $moved, $collections[$pickedCollection] ?? '')
                    : $this->myDataNotices($commentChanged || $copiesChanged || ($changedFields !== [] && $fieldsSaved) || $movedAway, $fieldsSaved, $moved);

                if ($isModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    // Over a collection page: only that card changes, the notices are toasts - a flash would wait in
                    // the session for whatever page comes next
                    if ($context === self::CONTEXT_COLLECTION) {
                        return $this->render('my_data/_your_copy_saved_stream.html.twig', [
                            'item_id' => $itemId,
                            'puzzle_id' => $puzzleId,
                            'comment' => $item->comment,
                            'copies' => $item->copies,
                            'moved' => $movedAway,
                            // Opened from elsewhere ("Add details", an old link) the page under the modal is not the
                            // collection's: its cards and count are not this collection's to change
                            'over_its_page' => $returnUrl === $storedPageUrl,
                            'remaining_count' => $movedAway && $returnUrl === $storedPageUrl ? $this->getCollectionItems->countByCollectionAndPlayer($storedCollection === self::MAIN_COLLECTION ? null : $storedCollection, $viewer->playerId) : null,
                            'left_collection_id' => $storedCollection === self::MAIN_COLLECTION ? null : $storedCollection,
                            'notices' => $notices,
                        ]);
                    }

                    $this->flashAll($notices);

                    return $this->render('my_data/_row_saved_stream.html.twig');
                }

                $this->flashAll($notices);

                return $this->redirect($returnUrl, Response::HTTP_SEE_OTHER);
            }
        }

        // What the sheet shows beside its form - one statement, in place of loading the puzzle and its brand; read only
        // when the sheet is shown, so a save costs nothing more
        $copy = $this->getYourCopy->ofOwnItem($itemId, $viewer->playerId) ?? throw new CollectionItemNotFound();

        $response = $this->render($isModal ? 'my_data/_puzzle_row_modal.html.twig' : 'my_data/puzzle_row.html.twig', [
            'item' => $item,
            'copy' => $copy,
            'comment' => $comment,
            'copies' => $typedCopies,
            'copies_error' => $copiesError,
            'collections' => $collections,
            'picked_collection' => $pickedCollection,
            'collection_error' => $collectionError,
            'comment_error' => $commentError,
            'solved' => $this->getExportablePuzzleSolveSummary->forPuzzles($viewer->playerId, [$puzzleId])[$puzzleId] ?? null,
            // "Where it is" / "Bought from" offer the owner's own earlier texts (one statement, only with such a field)
            'my_fields' => new CustomFieldsForm($ownFields->fields, $inputs, $problems, $this->ownValueSuggestions->forCollectionItemFieldsOfSignedInViewer($ownFields->fields)),
            'return_url' => $returnUrl,
            'context' => $context,
            'in_modal' => $isModal,
        ]);

        // A refused save is never a 200: Turbo Drive drops a 200 answer to a form submission
        if ($problems !== [] || $collectionError !== null || $commentError !== null || $copiesError !== null) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Same URL, two bodies - and the owner's own values are in the page
        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The number of copies as typed - null = not a whole number from 1 to CollectionItem::MAX_COPIES.
     */
    public static function copiesOf(string $typed): null|int
    {
        if (preg_match('/^\d{1,3}$/', $typed) !== 1) {
            return null;
        }

        $copies = (int) $typed;

        return $copies >= 1 && $copies <= CollectionItem::MAX_COPIES ? $copies : null;
    }

    /**
     * Where a sheet opened without a (valid) `?return=` goes back to: the collection page it belongs to when it was
     * opened from one, else My data's puzzles.
     */
    private function defaultReturnUrl(null|string $context, CollectionItem $item): string
    {
        if ($context !== self::CONTEXT_COLLECTION) {
            return $this->generateUrl('my_data', ['tab' => 'puzzles']);
        }

        return $item->collection !== null
            ? $this->generateUrl('collection_detail', ['collectionId' => $item->collection->id->toString()])
            : $this->generateUrl('system_collection_detail', ['playerId' => $item->player->id->toString()]);
    }

    /**
     * My data's own words, as they always were: "Saved." for what was saved, beside a warning for what was not.
     *
     * @return list<array{type: string, text: string}>
     */
    private function myDataNotices(bool $saved, bool $fieldsSaved, null|false|int $moved): array
    {
        $notices = [];

        if ($saved) {
            $notices[] = ['type' => 'success', 'text' => $this->translator->trans('my_data.edit.saved')];
        }

        if ($moved === 0) {
            $notices[] = ['type' => 'warning', 'text' => $this->translator->trans('my_data.edit.not_moved')];
        }

        if ($fieldsSaved === false || $moved === false) {
            $notices[] = ['type' => 'warning', 'text' => $this->translator->trans('my_data.edit.partly_saved')];
        }

        return $notices;
    }

    /**
     * Over a collection page: one toast saying what happened to "Your copy" - never "saved" beside a failure.
     *
     * @return list<array{type: string, text: string}>
     */
    private function collectionNotices(bool $changed, bool $fieldsSaved, null|false|int $moved, string $collectionName): array
    {
        if ($fieldsSaved === false) {
            return [['type' => 'warning', 'text' => $this->translator->trans('your_copy.fields_not_saved')]];
        }

        if ($moved === false) {
            return [['type' => 'warning', 'text' => $this->translator->trans('your_copy.not_moved')]];
        }

        $notices = [];

        if ($changed && $moved !== 0) {
            $notices[] = ['type' => 'success', 'text' => $moved !== null
                ? $this->translator->trans('your_copy.moved', ['%collection%' => $collectionName])
                : $this->translator->trans('your_copy.saved')];
        }

        if ($moved === 0) {
            $notices[] = ['type' => 'warning', 'text' => $this->translator->trans('my_data.edit.not_moved')];
        }

        return $notices;
    }

    /**
     * @param list<array{type: string, text: string}> $notices
     */
    private function flashAll(array $notices): void
    {
        foreach ($notices as $notice) {
            $this->addFlash($notice['type'], $notice['text']);
        }
    }

    /**
     * @param array<string, string> $collections the collections offered
     */
    private function collectionRefusal(string $pickedCollection, array $collections, CollectionItem $item): null|string
    {
        if (isset($collections[$pickedCollection]) === false) {
            return $this->translator->trans('my_data.edit.collection_unknown');
        }

        try {
            $target = $this->collectionRepository->getOwnedBy($pickedCollection === self::MAIN_COLLECTION ? null : $pickedCollection, $item->player);
        } catch (CollectionNotFound) {
            return $this->translator->trans('my_data.edit.collection_unknown');
        }

        if ($this->collectionItemRepository->findByCollectionPlayerAndPuzzle($target, $item->player, $item->puzzle) !== null) {
            return $this->translator->trans('my_data.edit.collection_holds_it');
        }

        return null;
    }

    /**
     * The comment form's limit, in its words - null = the comment can be stored. Shared with the cell edited in place.
     */
    public static function commentRefusal(string $comment, TranslatorInterface $translator): null|string
    {
        if (mb_strlen($comment) <= self::COMMENT_MAX_LENGTH) {
            return null;
        }

        return $translator->trans(self::COMMENT_TOO_LONG, ['%count%' => self::COMMENT_MAX_LENGTH, '{{ limit }}' => self::COMMENT_MAX_LENGTH], 'validators');
    }

    /**
     * Never throws: the comment is saved and answered.
     *
     * @return false|int how many items the handler moved (SelectedPuzzlesOutcome::$changed) - false = it failed
     */
    private function move(string $playerId, string $puzzleId, string $storedCollection, string $pickedCollection): false|int
    {
        try {
            $outcome = $this->messageBus->dispatch(new MovePuzzlesToCollection(
                playerId: $playerId,
                puzzleIds: [$puzzleId],
                sourceCollectionId: $storedCollection === self::MAIN_COLLECTION ? null : $storedCollection,
                targetCollectionId: $pickedCollection === self::MAIN_COLLECTION ? null : $pickedCollection,
            ))->last(HandledStamp::class)?->getResult();

            return $outcome instanceof SelectedPuzzlesOutcome ? $outcome->changed : false;
        } catch (\Throwable $exception) {
            $this->logger->warning('A puzzle could not be moved to another collection from My data - its comment was saved', [
                'puzzleId' => $puzzleId,
                'exception' => $exception,
            ]);

            return false;
        }
    }
}
