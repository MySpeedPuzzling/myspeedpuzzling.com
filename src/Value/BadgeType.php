<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\BadgeResult;

enum BadgeType: string
{
    case Supporter = 'supporter';
    case PuzzlesSolved = 'puzzles_solved';
    case PiecesSolved = 'pieces_solved';
    case Speed500Pieces = 'speed_500_pieces';
    case Streak = 'streak';
    case TeamPlayer = 'team_player';
    case ZenPuzzler = 'zen_puzzler';
    case FirstTry = 'first_try';
    case Unboxed = 'unboxed';
    case BrandExplorer = 'brand_explorer';
    case Marathoner = 'marathoner';
    case Photographer = 'photographer';
    case SteadyHands = 'steady_hands';
    case Librarian = 'librarian';
    case SpeedDemon1000 = 'speed_1000_pieces';
    case WeekendPuzzler = 'weekend_puzzler';
    case Cataloger = 'cataloger';
    case MuscleMemory = 'muscle_memory';
    case MuscleMemoryUnboxed = 'muscle_memory_unboxed';
    case NightOwl = 'night_owl';
    case Competitor = 'competitor';
    case OnlineCompetitor = 'online_competitor';
    case SantaClaus = 'santa_claus';

    public function isTiered(): bool
    {
        return !in_array($this, [self::Supporter, self::SantaClaus], true);
    }

    /**
     * The single-tier achievements, in the order they are shelved: a bonus to whoever holds one - it counts in their
     * own total only (nobody is short of one they could not earn yet)
     *
     * @return list<self>
     */
    public static function singleTier(): array
    {
        return [self::Supporter, self::SantaClaus];
    }

    /**
     * The single-tier achievements among a player's badge rows, in the order of singleTier()
     *
     * @param list<BadgeResult> $badges
     * @return list<self>
     */
    public static function heldSingleTier(array $badges): array
    {
        $held = [];

        foreach ($badges as $badge) {
            if ($badge->type->isTiered() === false) {
                $held[$badge->type->value] = true;
            }
        }

        return array_values(array_filter(self::singleTier(), static fn (self $type): bool => isset($held[$type->value])));
    }

    public function translationKey(): string
    {
        return 'badges.badge.' . $this->value;
    }
}
