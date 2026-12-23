<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What stands beside a field's name (docs/design-system/forms.md). Only words for the reader: what a form accepts and
 * what the browser stops is never decided here. A mark that lies is worse than none.
 */
enum FieldMark: string
{
    /** The star: without it the form is refused, whatever the type says about `required` */
    case Needed = 'needed';

    /** The word "optional": empty is fine, whatever the type says about `required` */
    case Optional = 'optional';

    /** Both are in the label and the class `required` picks one - for a script that toggles it (time and date of a result) */
    case Changes = 'changes';

    /** Nothing: the field already has an answer, or it is a switch or a tick that may stay off */
    case None = 'none';
}
