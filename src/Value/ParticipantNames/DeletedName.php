<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

/**
 * What stands in place of a name deleted for good (docs/features/competitions-management/hidden-names.md "Deleting a
 * name"): "Hidden Puzzler 4F2A". The tag belongs to the deletion - the same in every place it reached, another one for
 * another person. So two deleted people stay two for a judge and for everything that takes one name for one person (a
 * ranking over time, the duplicates of the sheet, an import), and the public reads the words without the tag.
 */
final class DeletedName
{
    private const string WORDS = 'Hidden Puzzler';

    public static function withTag(string $tag): string
    {
        return self::WORDS . ' ' . $tag;
    }

    public static function newTag(): string
    {
        return strtoupper(bin2hex(random_bytes(2)));
    }

    /**
     * A text for the public, without the tags: "Hidden Puzzler 4F2A & Ann" is "Hidden Puzzler & Ann" in the page's language
     */
    public static function withoutTags(string $text, string $hiddenName): string
    {
        return preg_replace_callback('/\b' . self::WORDS . ' [0-9A-F]{4}\b/', static fn (): string => $hiddenName, $text) ?? $text;
    }

    public static function is(null|string $name): bool
    {
        return $name !== null && preg_match('/^' . self::WORDS . ' [0-9A-F]{4}( \d+)?$/', $name) === 1;
    }
}
