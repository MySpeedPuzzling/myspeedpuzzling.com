<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How people answer an organiser's own question (docs/features/competitions-management/registration.md "Own questions").
 * Fixed once the question is saved: another kind is another question.
 */
enum RegistrationQuestionKind: string
{
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Number = 'number';
    case OneOfList = 'one_of_list';
    case SeveralOfList = 'several_of_list';
    // Two marks, not a tick: an empty tick cannot be told from "not answered"
    case YesNo = 'yes_no';
    // Names of other puzzlers
    case People = 'people';
    // The name of the pair or team and who else is in it, asked for pair and team rounds. A wish: the organisers make the pairs
    case PairOrTeam = 'pair_or_team';

    public function hasOptions(): bool
    {
        return $this === self::OneOfList || $this === self::SeveralOfList;
    }

    /** Never the pair or team: whoever still looks for a partner could not register */
    public function mayHaveToBeAnswered(): bool
    {
        return $this !== self::PairOrTeam;
    }

    /** It belongs to the rounds the pairs and teams are made in */
    public function alwaysNamesItsRounds(): bool
    {
        return $this === self::PairOrTeam;
    }
}
