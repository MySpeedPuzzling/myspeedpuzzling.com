<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use Closure;

/**
 * Finds one person's name in a text that is their name, or lists several people: "Jane Doe", "Team Jane Doe",
 * "Team of Jane Doe", "Jane Doe & Ann Bee". A name inside a sentence is not found - nobody could say where it ends.
 */
readonly final class NameInText
{
    private const string BEFORE_PEOPLE = '/^\s*(?:team of|team|tým|équipe|equipo)[\s:]+(?=\S)/ui';
    private const string BETWEEN_PEOPLE = '/(\s*[&+,;\/|]\s*|\s+(?:and|und|et|y|a|with)\s+)/ui';

    /**
     * @param Closure(string): bool $isTheirs
     */
    public function __construct(
        private Closure $isTheirs,
    ) {
    }

    public function isIn(null|string $text): bool
    {
        return $text !== null && $this->replacedIn($text, '') !== $text;
    }

    /**
     * As it is written there, without the people around it; null when it is not there
     */
    public function foundIn(null|string $text): null|string
    {
        $found = null;
        $asked = new self(function (string $piece) use (&$found): bool {
            $isTheirs = ($this->isTheirs)($piece);

            if ($isTheirs) {
                $found ??= trim($piece);
            }

            return $isTheirs;
        });
        $asked->replacedIn($text ?? '', '');

        return $found;
    }

    /**
     * The text with the replacement where the name was; the very same text when it is not there
     */
    public function replacedIn(string $text, string $replacement): string
    {
        if (trim($text) === '') {
            return $text;
        }

        // First as a whole: "Doe, Jane" is one person
        if (($this->isTheirs)($text)) {
            return $replacement;
        }

        if (preg_match(self::BEFORE_PEOPLE, $text, $before) === 1) {
            $rest = substr($text, strlen($before[0]));
            $replaced = $this->replacedIn($rest, $replacement);

            return $replaced === $rest ? $text : $before[0] . $replaced;
        }

        $pieces = preg_split(self::BETWEEN_PEOPLE, $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($pieces === false || count($pieces) === 1) {
            return $text;
        }

        foreach ($pieces as $index => $piece) {
            // Every other piece is what stands between two people
            if ($index % 2 === 0 && trim($piece) !== '' && ($this->isTheirs)($piece)) {
                $pieces[$index] = $replacement;
            }
        }

        return implode('', $pieces);
    }
}
