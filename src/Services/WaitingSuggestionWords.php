<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\OwnWaitingSuggestion;
use SpeedPuzzling\Web\Results\PendingFieldProposal;
use SpeedPuzzling\Web\Results\PendingProposalLocks;
use SpeedPuzzling\Web\Results\WaitingSuggestions;
use SpeedPuzzling\Web\Value\ProposedFieldValue;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What waits for a puzzle in the player's words, on the form "Suggest a change" (docs/features/puzzle-approvals.md
 * "Several proposals at once"). A photo is only "a new photo": nobody approved it yet.
 */
readonly final class WaitingSuggestionWords
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function forForm(PendingProposalLocks $locks, string $playerId): WaitingSuggestions
    {
        $others = [];
        $own = [];

        foreach ($locks->waiting as $proposal) {
            if ($proposal->playerId === $playerId) {
                $own[$proposal->changeRequestId][] = $proposal;

                continue;
            }

            $place = $proposal->value->field->formPlace();
            $others[$place] = [...$others[$place] ?? [], ...$this->words($proposal->value)];
        }

        return new WaitingSuggestions(
            // Two people may have suggested the same code or name next to something else - read once
            array_map(static fn (array $words): string => implode(', ', array_unique($words)), $others),
            array_map($this->own(...), array_values($own)),
        );
    }

    /**
     * Several values in one line - "1500, 4005555011897".
     *
     * @param list<ProposedFieldValue> $values
     */
    public function line(array $values): string
    {
        return implode(', ', array_merge(...array_map($this->words(...), $values)));
    }

    /**
     * The fields by the labels the form gives them.
     *
     * @param list<PuzzleProposalField> $fields
     */
    public function labels(array $fields): string
    {
        return implode(', ', array_map(fn (PuzzleProposalField $field): string => $this->translator->trans($field->formLabel()), $fields));
    }

    /**
     * @param non-empty-list<PendingFieldProposal> $proposals every field of one request
     */
    private function own(array $proposals): OwnWaitingSuggestion
    {
        $places = [];

        foreach ($proposals as $proposal) {
            $place = $proposal->value->field->formPlace();
            $places[$place] = [...$places[$place] ?? [], ...$this->words($proposal->value)];
        }

        return new OwnWaitingSuggestion(
            $proposals[0]->changeRequestId,
            array_map(static fn (array $words): string => implode(', ', $words), $places),
            count($proposals) > 1
                ? $this->labels(array_map(static fn (PendingFieldProposal $proposal): PuzzleProposalField => $proposal->value->field, $proposals))
                : null,
            array_any($proposals, static fn (PendingFieldProposal $proposal): bool => $proposal->value->field === PuzzleProposalField::BoxImageWrong),
        );
    }

    /**
     * @return list<string>
     */
    private function words(ProposedFieldValue $value): array
    {
        return match ($value->field) {
            PuzzleProposalField::Image => [$this->translator->trans('puzzle_report.waiting.new_photo')],
            PuzzleProposalField::BoxImage => [$this->translator->trans('puzzle_report.waiting.box_photo')],
            PuzzleProposalField::BoxImageWrong => [$this->translator->trans('puzzle_report.waiting.box_wrong')],
            PuzzleProposalField::EanAbsent => [$this->translator->trans('puzzle_report.waiting.ean_absent')],
            PuzzleProposalField::Name => [$this->translator->trans('puzzle_report.waiting.main_title', ['%value%' => $this->shown($value->added[0] ?? '')])],
            PuzzleProposalField::NameLanguage => [$this->translator->trans('puzzle_report.waiting.main_title_language', ['%value%' => $this->language($value->added[0] ?? '')])],
            // The whole list in its order, as one value
            PuzzleProposalField::Artists => [$value->added !== []
                ? implode(', ', array_map($this->shown(...), $value->added))
                : $this->translator->trans('puzzle_report.waiting.no_artists')],
            PuzzleProposalField::Ean, PuzzleProposalField::IdentificationNumber => $this->codes($value),
            default => $this->listed($value),
        };
    }

    /**
     * One code comes and one goes: the new one stands instead of the old one. With more of them nobody can say which one
     * replaces which.
     *
     * @return list<string>
     */
    private function codes(ProposedFieldValue $value): array
    {
        if (count($value->added) !== 1 || count($value->removed) !== 1) {
            return $this->listed($value);
        }

        return [$this->translator->trans('puzzle_report.waiting.instead_of', [
            '%new%' => $this->shown($value->added[0]),
            '%old%' => $this->shown($value->removed[0]),
        ])];
    }

    /**
     * What comes, then each one that goes.
     *
     * @return list<string>
     */
    private function listed(ProposedFieldValue $value): array
    {
        return [
            ...array_map($this->shown(...), $value->added),
            ...array_map(fn (string|PuzzleName $removed): string => $this->translator->trans('puzzle_report.waiting.remove', ['%value%' => $this->shown($removed)]), $value->removed),
        ];
    }

    private function language(string|PuzzleName $tag): string
    {
        return is_string($tag) && $tag !== ''
            ? PuzzleNameLanguageChoices::label($tag, $this->translator->getLocale())
            : $this->translator->trans('puzzle_names.main_title_language_not_set');
    }

    private function shown(string|PuzzleName $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return $value->name . ($value->language !== null ? ' (' . PuzzleNameLanguageChoices::label($value->language, $this->translator->getLocale()) . ')' : '');
    }
}
