<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetFeedSkillTiers;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DifficultyTier;

/**
 * What the old Recent activity showed members on its rows, for a page of feed cards: the puzzles' difficulty corner and
 * the people's skill tier icon. Members only (the viewer decides, as ResolveDifficultyTiers) - for everyone else
 * nothing is queried; otherwise one statement for the page's puzzles and one for its people, never per card. A
 * masked (private) person carries no id, so never a tier.
 */
readonly final class HomeFeedTiers
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private ResolveDifficultyTiers $resolveDifficultyTiers,
        private GetFeedSkillTiers $getFeedSkillTiers,
    ) {
    }

    /**
     * @param list<FeedCard> $cards
     * @return array{difficulty: null|array<string, DifficultyTier>, skill: null|array<string, string>}
     */
    public function forCards(array $cards): array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer?->activeMembership !== true) {
            return ['difficulty' => null, 'skill' => null];
        }

        $puzzleIds = [];
        $playerIds = [];
        $person = static function (null|FeedMember $member) use (&$playerIds): void {
            if ($member !== null && $member->isPrivate === false && $member->playerId !== null && Uuid::isValid($member->playerId)) {
                $playerIds[] = strtolower($member->playerId);
            }
        };
        $row = static function (FeedRow $row) use (&$puzzleIds, $person): void {
            if ($row->puzzleId !== null && Uuid::isValid($row->puzzleId)) {
                $puzzleIds[] = $row->puzzleId;
            }

            $person($row->actor);

            foreach ($row->members as $member) {
                $person($member);
            }
        };

        foreach ($cards as $card) {
            if ($card->row !== null) {
                $row($card->row);
            }

            foreach ($card->rows as $item) {
                $row($item);
            }

            if ($card->beat !== null) {
                $puzzleIds[] = $card->beat->puzzleId;
                $person($card->beat->player);
            }
        }

        return [
            'difficulty' => $puzzleIds === [] ? [] : $this->resolveDifficultyTiers->forViewer($viewer, $puzzleIds),
            'skill' => $playerIds === [] ? [] : $this->getFeedSkillTiers->byPlayerIds(array_values(array_unique($playerIds))),
        ];
    }
}
