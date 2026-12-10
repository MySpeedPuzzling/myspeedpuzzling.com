<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format;

use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One shape of a ticketing tool's export the roster import recognises by its headers (docs/features/leagues/roster-import.md
 * "Export formats"). Another tool's export = one more class (usually extending HeaderSignatureFormat) + a test - the join,
 * the previews and the import know no format. Pure: headers in, columns out.
 */
#[AutoconfigureTag]
interface RosterExportFormat
{
    /** Shown to nobody; names the format in notes and tests - never change it once used */
    public function key(): string;

    public function role(): RosterFileRole;

    /**
     * The columns this format reads when the headers are its shape, null when they are not. The answer is the whitelist:
     * a column not returned here is never read.
     *
     * @param list<string> $headers as written in the file
     * @return null|array<value-of<RosterField>, int> field => column index; always has the order number, except for a
     *                                                 participant list (RosterFileRole::ParticipantList)
     */
    public function columns(array $headers): null|array;

    /**
     * Is a file of these headers this export beyond doubt - by columns no ordinary participant list has? Only then is a
     * single uploaded file read as a roster; any other single file keeps the participant import's own path.
     *
     * @param list<string> $headers as written in the file
     */
    public function recognisedAlone(array $headers): bool;
}
