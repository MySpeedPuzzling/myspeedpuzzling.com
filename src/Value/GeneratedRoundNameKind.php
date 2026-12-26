<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a round's name we made ourselves says (GeneratedRoundName) - stored, so a value is never renamed
 */
enum GeneratedRoundNameKind: string
{
    // "Solo", "Pairs 2"
    case Category = 'category';
    // "Pairs – Challenge 5", "Pairs – Challenges 1 + 2"
    case Challenges = 'challenges';
    // The Qualification template's stages: "Group B", "Semifinal 1", "Final"
    case Group = 'group';
    case Semifinal = 'semifinal';
    case Final = 'final';
}
