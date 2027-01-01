<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;

/**
 * Whom somebody registers together with them, for every round of the form where one person registers the whole pair or team
 * (templates/_whole_team_fields.html.twig)
 */
readonly final class WholeTeamForm
{
    private function __construct(
        /** @var non-empty-list<WholeTeamField> */
        public array $fields,
    ) {
    }

    /**
     * @param array<string, string> $errors field => translation key, of the whole form
     * @param list<string> $tickedRoundIds
     *
     * @return null|self null = people register one by one in every round they can add
     */
    public static function of(null|RoundChoice $choice, RegistrationOwnAnswers $sent, array $errors = [], array $tickedRoundIds = []): null|self
    {
        $fields = [];

        foreach ($choice !== null ? $choice->rounds : [] as $round) {
            // In one of theirs already the pair or team is changed on its own card
            if ($round->teamPlaces === null || $round->isOffered() === false || isset($choice->mine[$round->id])) {
                continue;
            }

            $fields[] = new WholeTeamField(
                $round,
                $sent->to($round->id),
                max(1, $round->teamPlaces - 1),
                error: $errors[WholeTeamRefusal::fieldOf($round->id)] ?? null,
                isHidden: in_array($round->id, $tickedRoundIds, true) === false,
            );
        }

        return $fields === [] ? null : new self($fields);
    }

    /** Nothing of it is asked yet: none of its rounds is ticked */
    public function isHidden(): bool
    {
        return array_all($this->fields, static fn (WholeTeamField $field): bool => $field->isHidden);
    }

    /**
     * @return array<string, string> field => the id its mistake is linked to, in the page's order
     */
    public function anchors(): array
    {
        return array_column(array_map(static fn (WholeTeamField $field): array => [WholeTeamRefusal::fieldOf($field->round->id), $field->id()], $this->fields), 1, 0);
    }
}
