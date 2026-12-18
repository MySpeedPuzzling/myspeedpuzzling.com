<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\InputBag;

/**
 * What the unofficial result forms send (the desk's add / correct, the venue's "Send your time"): `names[]`, a time as
 * `hours` / `minutes` / `seconds` - or `unfinished` with `pieces_placed` - `missing_pieces` (desk), `note`. Parsed
 * leniently: what is wrong is said by the handler's rules (UnofficialResultRules), never here.
 */
readonly final class UnofficialResultInput
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $missingPieces,
        public null|string $note,
    ) {
    }

    /**
     * @param InputBag<string> $post
     */
    public static function fromPost(InputBag $post): self
    {
        $names = [];

        foreach ($post->all('names') as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        $unfinished = $post->getBoolean('unfinished');
        $seconds = $unfinished ? null : SolvingTime::fromHoursMinutesSeconds(
            self::number($post->get('hours')),
            self::number($post->get('minutes')),
            self::number($post->get('seconds')),
        )->seconds;
        $note = $post->get('note');

        return new self(
            names: $names,
            seconds: $seconds,
            piecesPlaced: $unfinished ? self::number($post->get('pieces_placed')) : null,
            missingPieces: $unfinished ? null : self::number($post->get('missing_pieces')),
            note: is_string($note) ? $note : null,
        );
    }

    private static function number(mixed $value): null|int
    {
        if (!is_string($value) || trim($value) === '' || preg_match('/^\s*\d{1,6}\s*$/', $value) !== 1) {
            return null;
        }

        return (int) trim($value);
    }
}
