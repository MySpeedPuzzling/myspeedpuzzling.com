<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The Turbo Stream after "Remove from X" in a puzzle's ⋯ list, and after its Undo: each page changes what it shows of it.
 * Which page it was say the form's `context` and `currentCollectionId`, what is true now says the database.
 */
readonly final class CollectionRemovalResponder
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private GetCollectionItems $getCollectionItems,
        private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        private GetBorrowedPuzzles $getBorrowedPuzzles,
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private Environment $twig,
    ) {
    }

    /**
     * @param null|string $changedCollectionId the collection it left or came back to, null = the main one
     * @param null|string $backAsItemId after an Undo: the item's id on the card that left - another one is drawn anew
     */
    public function answer(
        Request $request,
        string $playerId,
        string $puzzleId,
        null|string $changedCollectionId,
        string $message,
        string $type = 'success',
        null|UndoOffer $undo = null,
        null|string $backAsItemId = null,
    ): Response {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);
        // Read before the write, maybe
        $this->getUserPuzzleStatuses->reset();

        $context = $request->request->getString('context', 'detail');
        $shown = $request->request->getString('currentCollectionId');
        $shownCollectionId = in_array($shown, ['', Collection::SYSTEM_ID], true) ? null : $shown;

        $page = match ($context) {
            'collection-detail' => [
                'item' => $this->getCollectionItems->getByPuzzleIdAndPlayerId($puzzleId, $playerId, $shownCollectionId),
                'count' => $this->getCollectionItems->countByCollectionAndPlayer($shownCollectionId, $playerId),
                'is_the_list' => $shownCollectionId === $changedCollectionId,
            ],
            'unsolved-detail' => [
                'item' => $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $playerId),
                'count' => $this->getUnsolvedPuzzles->countByPlayerId($playerId) + $this->getBorrowedPuzzles->countUnsolvedByHolderId($playerId),
            ],
            'solved-detail' => ['item' => $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $playerId)],
            // The wishlist page's ⋯ lists, a row, the puzzle page
            default => [],
        };

        return new Response($this->twig->render('collections/_removal_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerId),
            'context' => $context,
            'shown_collection_id' => $shownCollectionId ?? Collection::SYSTEM_ID,
            'back_as_item_id' => $backAsItemId,
            'message' => $message,
            'message_type' => $type,
            'undo' => $undo,
            ...$page,
        ]), headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]);
    }
}
