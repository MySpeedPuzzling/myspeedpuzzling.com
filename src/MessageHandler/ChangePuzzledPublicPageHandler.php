<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerYearRecapNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmPuzzledPublicPage;
use SpeedPuzzling\Web\Message\ChangePuzzledPublicPage;
use SpeedPuzzling\Web\Repository\PlayerYearRecapRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The opt-in public page of a player's Puzzled year (docs/features/puzzled-2026.md "The public page"): off by default,
 * the owner turns it on and off on their story's share step. Everything is checked before anything changes:
 * - a private owner opens it only after the warning (`privateOwnerConfirmed`) - a page already open needs nothing;
 * - turning it off closes it at once (the page answers 404 from the next request) and forgets the confirmation.
 * The recap exists - the story computed it before its share step was shown (EnsureYearRecap).
 */
#[AsMessageHandler]
readonly final class ChangePuzzledPublicPageHandler
{
    public function __construct(
        private PlayerYearRecapRepository $playerYearRecapRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerYearRecapNotFound
     * @throws PrivateOwnerMustConfirmPuzzledPublicPage
     */
    public function __invoke(ChangePuzzledPublicPage $message): void
    {
        $recap = $this->playerYearRecapRepository->getFor($message->playerId, $message->year);

        if ($message->enabled === false) {
            $recap->disablePublicPage();

            return;
        }

        $ownerIsPrivate = $recap->player->isPrivate;

        if ($recap->isPublicPageOpen($ownerIsPrivate)) {
            return;
        }

        if ($ownerIsPrivate && $message->privateOwnerConfirmed === false) {
            throw new PrivateOwnerMustConfirmPuzzledPublicPage();
        }

        // A private owner got here only with the confirmation
        $recap->enablePublicPage($this->clock->now(), $ownerIsPrivate);
    }
}
