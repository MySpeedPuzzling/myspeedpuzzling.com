<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the server asks the object storage to do - the name of its span in a Sentry trace (ObjectStorageTracing)
 */
enum ObjectStorageOperation: string
{
    case Exists = 'exists';
    case Read = 'read';
    case ReadStream = 'read_stream';
    case Write = 'write';
    case WriteStream = 'write_stream';
    case Delete = 'delete';
    case Copy = 'copy';
    case Move = 'move';
    case Metadata = 'metadata';
    case List = 'list';
    case DeleteMany = 'delete_many';
    case Visibility = 'visibility';
    case CreateDirectory = 'create_directory';
    case Probe = 'probe';
    // The cron that uploads what an outage left in the spool (UploadSpoolProcessor)
    case DrainWrite = 'drain_write';
    case DrainDelete = 'drain_delete';
}
