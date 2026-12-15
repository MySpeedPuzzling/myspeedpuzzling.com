<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How an operation on the object storage ended for its caller (ObjectStorageTracing)
 */
enum ObjectStorageOutcome: string
{
    case Ok = 'ok';
    // The caller got the exception (or, for "does it exist", an answer given without the storage)
    case Failed = 'failed';
    // The storage refused a write or delete: it waits in the upload spool, the caller goes on
    case Spooled = 'spooled';
    // The bytes (or the answer) came from a write still waiting in the spool
    case ServedFromSpool = 'served_from_spool';
    // The storage did not copy: the file was read and written again
    case CopiedByRewriting = 'copied_by_rewriting';
}
