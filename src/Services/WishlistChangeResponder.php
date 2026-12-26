<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The Turbo Stream after a puzzle came to or left the player's wishlist, or came back with Undo: each page changes what it
 * shows of it. Which page it was says the form's `context` (wishlist/_stream.html.twig), what is true now says the database.
 */
readonly final class WishlistChangeResponder
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private GetWishListItems $getWishListItems,
        private GetCollectionItems $getCollectionItems,
        private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private Environment $twig,
    ) {
    }

    /**
     * @param null|string $message null = the switch says it all
     * @param string $type of the message (_toast_stream.html.twig)
     */
    public function answer(Request $request, string $playerId, string $puzzleId, null|string $message, null|UndoOffer $undo = null, string $type = 'success'): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);
        $context = $request->request->getString('context', 'detail');

        if ($context === 'list') {
            return $this->stream('wishlist/_list_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'is_wished' => $this->getWishListItems->isPuzzleInWishList($playerId, $puzzleId),
                'count' => $this->getWishListItems->countByPlayerId($playerId),
                'message' => $message,
                'type' => $type,
                'undo' => $undo,
            ]);
        }

        // Read before the write, maybe
        $this->getUserPuzzleStatuses->reset();
        $collectionId = $request->request->getString('collection_id');

        return $this->stream('wishlist/_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerId),
            'message' => $message,
            'type' => $type,
            'undo' => $undo,
            'context' => $context,
            'collection_id' => $collectionId === '' ? Collection::SYSTEM_ID : $collectionId,
            // The card is drawn again; null = it is not on that list any more
            'item' => match ($context) {
                'collection-detail' => $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                    $puzzleId,
                    $playerId,
                    in_array($collectionId, ['', Collection::SYSTEM_ID], true) ? null : $collectionId,
                ),
                'unsolved-detail' => $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $playerId),
                'solved-detail' => $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $playerId),
                default => null,
            },
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function stream(string $template, array $parameters): Response
    {
        return new Response($this->twig->render($template, $parameters), headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]);
    }
}
