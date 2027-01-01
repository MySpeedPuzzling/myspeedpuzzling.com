<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** Why nothing changed in a pair or team that one person registered - `whole_team.refusal.*` */
enum WholeTeamRefusal: string
{
    // Not in a pair or team of that round (any more), or the link is dead
    case NotInTeam = 'not_in_team';
    // Only whoever looks after the pair or team changes this
    case NotCaptain = 'not_captain';
    // The round has begun or has a result, or the last day for changes is over
    case Closed = 'closed';
    case NameMissing = 'name_missing';
    case NameInvalid = 'name_invalid';
    case NameTooLong = 'name_too_long';
    case NoFreePlace = 'no_free_place';
    case AlreadyIn = 'already_in';
    // They took their place, or the organisers put them on the list: only they and the organisers change it
    case NotYours = 'not_yours';
    // The place belongs to another account by now
    case Taken = 'taken';
    // They are in another pair or team of the same round
    case InAnotherTeam = 'in_another_team';
    // Whoever is to look after the team has left it, or has not taken their place
    case NobodyToHandTo = 'nobody_to_hand_to';
    // Somebody took their place meanwhile: whoever gives the round back has to say what becomes of the pair or team
    case Unanswered = 'unanswered';

    /** Of the form, for a pair or team of this round */
    public static function fieldOf(string $roundId): string
    {
        return 'team-' . $roundId;
    }

    public function message(): string
    {
        return 'whole_team.refusal.' . $this->value;
    }
}
