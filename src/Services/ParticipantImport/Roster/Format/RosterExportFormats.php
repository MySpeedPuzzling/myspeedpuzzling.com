<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every ticketing export shape the roster import knows (tagged RosterExportFormat services). Stateless.
 */
readonly final class RosterExportFormats
{
    /**
     * @param iterable<RosterExportFormat> $formats
     */
    public function __construct(
        #[AutowireIterator(RosterExportFormat::class)]
        private iterable $formats,
    ) {
    }

    /**
     * Every format that takes the headers, with the columns it reads - one = recognised, none = not a ticketing export,
     * two or more = ambiguous (the file is refused, never guessed).
     *
     * @param list<string> $headers
     * @return list<array{format: RosterExportFormat, columns: array<value-of<RosterField>, int>}>
     */
    public function recognise(array $headers): array
    {
        $matches = [];

        foreach ($this->formats as $format) {
            $columns = $format->columns($headers);

            if ($columns !== null) {
                $matches[] = ['format' => $format, 'columns' => $columns];
            }
        }

        return $matches;
    }
}
