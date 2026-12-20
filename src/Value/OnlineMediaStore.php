<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where an evidence object lives (docs/features/online-competitions/README.md §5.11, venue.md §6) - a row keeps the
 * store it was uploaded to, so a change of configuration never sends an old row's reads and deletes to another bucket:
 * - primary: the site's own bucket (S3_*) - every row made before the online media got a bucket of their own;
 * - dedicated: the online media's own bucket (ONLINE_MEDIA_PRIMARY_*, Cloudflare R2 in the EU) - new uploads go there
 *   while it is configured (OnlineMediaStores::uploadStore());
 * - secondary: the second store that takes uploads while the first one is down.
 */
enum OnlineMediaStore: string
{
    case Primary = 'primary';
    case Secondary = 'secondary';
    case Dedicated = 'dedicated';
}
