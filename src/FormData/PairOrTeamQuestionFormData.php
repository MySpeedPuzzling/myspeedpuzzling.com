<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;

/**
 * "Pair or team" in the organiser's own questions (docs/features/competitions-management/registration.md "Own questions"): it has no
 * words to write, only what it asks and in which rounds. Its rules are RegistrationQuestionDraft::problems().
 */
final class PairOrTeamQuestionFormData
{
    public bool $asksPeople = true;

    public bool $asksTeamName = true;

    /** @var array<string> */
    public array $roundIds = [];

    /** @param list<string> $roundIds all of them ticked at first */
    public static function start(array $roundIds): self
    {
        $data = new self();
        $data->roundIds = $roundIds;

        return $data;
    }

    public static function fromQuestion(RegistrationQuestion $question): self
    {
        $data = new self();
        $data->asksPeople = $question->asksPeople;
        $data->asksTeamName = $question->asksTeamName;
        $data->roundIds = $question->roundIds;

        return $data;
    }

    public function draft(): RegistrationQuestionDraft
    {
        return new RegistrationQuestionDraft(asksTeamName: $this->asksTeamName, asksPeople: $this->asksPeople, roundIds: array_values($this->roundIds));
    }
}
