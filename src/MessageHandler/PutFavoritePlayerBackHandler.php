<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\CanNotFavoriteYourself;
use SpeedPuzzling\Web\Exceptions\PlayerIsAlreadyInFavorites;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutFavoritePlayerBack;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo after a favourite was taken off (docs/features/undo.md "People"). The favourites have no order and no day of their own.
 */
#[AsMessageHandler]
readonly final class PutFavoritePlayerBackHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PeopleWhoComeBack $peopleWhoComeBack,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutFavoritePlayerBack $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $favoritePlayer = $this->playerRepository->get($message->favoritePlayerId);

        if ($this->peopleWhoComeBack->toFavorites($message->playerId, $message->favoritePlayerId) === false) {
            throw new CanNotBePutBack();
        }

        try {
            $player->addFavoritePlayer($favoritePlayer);
        } catch (PlayerIsAlreadyInFavorites) {
            // Undo tapped twice, or added again somewhere else
        } catch (CanNotFavoriteYourself) {
            throw new CanNotBePutBack();
        }
    }
}
