<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\CollectionViewersLimitReached;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Message\StopSharingCollectionWith;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The people of "Only people I choose" right in the collection form (docs/features/collections/types-and-look.md,
 * decision 5): what the player search shows as chosen already, and saving the form's list through the messages of the
 * sharing page, which stays.
 */
readonly final class CollectionPeople
{
    public function __construct(
        private GetCollectionViewers $getCollectionViewers,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * TomSelect options of the people chosen already - the shape of the player search's answers. A person private to the
     * owner is the masked row of the sharing page (no name; GetCollectionViewers masks it already).
     *
     * @return list<array{value: string, text: string}>
     */
    public function chosen(string $ownerId, null|string $collectionId): array
    {
        return array_map(fn (CollectionViewerOverview $viewer): array => [
            'value' => $viewer->playerId,
            'text' => '<span>' . htmlspecialchars($viewer->isPrivate
                ? $this->translator->trans('secret_puzzler_name') . ' #' . strtoupper($viewer->playerCode)
                : PlayerDisplayName::of($viewer->playerName, $viewer->playerCode)) . '</span>',
        ], $this->getCollectionViewers->of($ownerId, $collectionId));
    }

    /**
     * Adds the new ones and takes off the ones no longer in the list.
     *
     * @param array<string> $playerIds
     * @return bool false = the limit stopped some of them
     */
    public function save(string $ownerId, null|string $collectionId, array $playerIds): bool
    {
        $before = array_map(static fn (CollectionViewerOverview $viewer): string => $viewer->playerId, $this->getCollectionViewers->of($ownerId, $collectionId));
        $wanted = array_map(strtolower(...), $playerIds);

        foreach (array_diff($before, $wanted) as $playerId) {
            $this->messageBus->dispatch(new StopSharingCollectionWith($ownerId, $collectionId, $playerId));
        }

        try {
            foreach (array_diff($wanted, $before) as $playerId) {
                $this->messageBus->dispatch(new ShareCollectionWith($ownerId, $collectionId, $playerId));
            }
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof CollectionViewersLimitReached) {
                throw $exception;
            }

            return false;
        }

        return true;
    }
}
