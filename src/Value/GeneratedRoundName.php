<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The mark of a round whose name we made ourselves (the event wizard): what the name says, so a page can say it in its
 * reader's language. The name itself stays stored as it was written; the mark counts only while that name is still exactly
 * our text (Services\RoundNames) - a renamed round, also one renamed by code that knows no marks, is shown as typed.
 */
readonly final class GeneratedRoundName
{
    /**
     * @param list<int> $numbers the challenges, or one number of a category or a stage; empty = no number
     */
    private function __construct(
        public GeneratedRoundNameKind $kind,
        public null|RoundCategory $category,
        public array $numbers,
    ) {
    }

    public static function category(RoundCategory $category, null|int $number = null): self
    {
        return new self(GeneratedRoundNameKind::Category, $category, $number !== null ? [$number] : []);
    }

    /**
     * @param non-empty-list<int> $numbers
     */
    public static function challenges(RoundCategory $category, array $numbers): self
    {
        return new self(GeneratedRoundNameKind::Challenges, $category, $numbers);
    }

    /**
     * @param int $stage the Qualification template's stage (0-based)
     */
    public static function stage(int $stage, null|int $number = null): null|self
    {
        $kind = match ($stage) {
            0 => GeneratedRoundNameKind::Group,
            1 => GeneratedRoundNameKind::Semifinal,
            2 => GeneratedRoundNameKind::Final,
            default => null,
        };

        return $kind !== null ? new self($kind, null, $number !== null ? [$number] : []) : null;
    }

    /**
     * As a query reads it (`cr.generated_name`)
     */
    public static function fromJson(null|string $json): null|self
    {
        return $json !== null ? self::fromStored(json_decode($json, true)) : null;
    }

    /**
     * Null for anything this code does not know (a kind written by newer code) - the round then shows its stored name
     */
    public static function fromStored(mixed $data): null|self
    {
        if (is_array($data) === false || is_string($data['kind'] ?? null) === false) {
            return null;
        }

        $kind = GeneratedRoundNameKind::tryFrom($data['kind']);
        $category = is_string($data['category'] ?? null) ? RoundCategory::tryFrom($data['category']) : null;
        $numbers = is_array($data['numbers'] ?? null) ? array_values(array_filter($data['numbers'], is_int(...))) : [];

        $complete = match ($kind) {
            null => false,
            GeneratedRoundNameKind::Category => $category !== null,
            GeneratedRoundNameKind::Challenges => $category !== null && $numbers !== [],
            GeneratedRoundNameKind::Group, GeneratedRoundNameKind::Semifinal, GeneratedRoundNameKind::Final => true,
        };

        return $kind !== null && $complete ? new self($kind, $category, $numbers) : null;
    }

    /**
     * @return array{kind: string, category: null|string, numbers: list<int>}
     */
    public function toStored(): array
    {
        return [
            'kind' => $this->kind->value,
            'category' => $this->category?->value,
            'numbers' => $this->numbers,
        ];
    }
}
